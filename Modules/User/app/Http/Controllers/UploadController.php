<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Upload\OrderImageUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\User\Http\Requests\Upload\UploadDeleteRequest;
use Modules\User\Http\Requests\Upload\UploadsStoreRequest;
use Modules\User\Http\Requests\Upload\UploadStoreRequest;
use Throwable;

class UploadController extends Controller
{
    public function __construct(private OrderImageUploadService $orderImageUploadService) {}

    public function upload(UploadStoreRequest $request): JsonResponse
    {
        DB::beginTransaction();
        $path = null;
        $reused = false;

        try {
            $file = $request->file('file') ?? $request->file('image') ?? $request->file('files');
            $path = $this->orderImageUploadService->store(
                $file,
                $this->currentOwner(),
                (string) $request->input('folder', 'uploads'),
                $request->input('subfolder'),
                $reused
            );

            DB::commit();

            return $this->apiResponse(true, 'Tạo thành công', '/storage/'.$path);
        } catch (Throwable $exception) {
            DB::rollBack();

            // `$reused` = service trả lại ảnh đã tải lên từ trước (trùng nội dung).
            // File đó KHÔNG phải rác của lượt này — đơn/lượt tải khác đang trỏ vào,
            // xoá là cướp ảnh của họ.
            if (! empty($path) && ! $reused) {
                Storage::disk('public')->delete($path);
            }

            return $this->apiResponse(false, 'Tạo thất bại: '.$exception->getMessage());
        }
    }

    public function uploads(UploadsStoreRequest $request): JsonResponse
    {
        DB::beginTransaction();
        $storedPaths = [];
        $createdPaths = [];

        try {
            $files = $request->file('files', []);
            $folder = (string) $request->input('folder', 'uploads');
            $subfolder = $request->input('subfolder');
            $owner = $this->currentOwner();

            foreach ($files as $file) {
                $reused = false;
                $path = $this->orderImageUploadService->store($file, $owner, $folder, $subfolder, $reused);

                $storedPaths[] = $path;

                if (! $reused) {
                    $createdPaths[] = $path;
                }
            }

            DB::commit();

            $urls = array_map(static fn ($path) => '/storage/'.$path, $storedPaths);

            return $this->apiResponse(true, 'Tạo thành công', $urls);
        } catch (Throwable $exception) {
            DB::rollBack();

            // Chỉ dọn file lượt này thực sự GHI MỚI. Ảnh trùng nội dung được service
            // trả lại nguyên bản cũ — xoá là cướp ảnh của lượt tải/đơn khác.
            foreach ($createdPaths as $path) {
                Storage::disk('public')->delete($path);
            }

            return $this->apiResponse(false, 'Tạo thất bại: '.$exception->getMessage());
        }
    }

    public function destroy(UploadDeleteRequest $request): JsonResponse
    {
        $rawPath = (string) $request->input('path', '');
        $rawPath = trim($rawPath);
        if ($rawPath === '') {
            return $this->apiResponse(false, 'Đường dẫn không hợp lệ.');
        }

        if (str_starts_with($rawPath, 'http://') || str_starts_with($rawPath, 'https://')) {
            $rawPath = (string) parse_url($rawPath, PHP_URL_PATH);
        }

        $relative = ltrim($rawPath, '/');
        if (str_starts_with($relative, 'storage/')) {
            $relative = substr($relative, strlen('storage/'));
        }

        $relative = str_replace('\\', '/', $relative);
        if ($relative === '' || str_contains($relative, '..')) {
            return $this->apiResponse(false, 'Đường dẫn không hợp lệ.');
        }

        $owner = $this->currentOwner();
        if (! $owner) {
            return response()->json(['status' => false, 'message' => self::UNAUTHENTICATED_MESSAGE], 401);
        }
        if ($owner->is_staff !== User::IS_STAFF) {
            $ownerPrefix = $owner->storageFolderSlug().'/';
            if (! str_starts_with($relative, $ownerPrefix)) {
                return response()->json([
                    'status' => false,
                    'message' => 'Bạn không có quyền xoá tệp tin này.',
                ], 403);
            }
        }

        if (! Storage::disk('public')->exists($relative)) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        }

        $deleted = $this->deleteUploadWithSiblings($relative);

        // Không có log là không truy được: đơn 2600LC mất ảnh gốc mà nhật ký sạch
        // trơn, phải suy ngược từ mtime thư mục mới ra thủ phạm.
        Log::info('[Upload] Khách xoá ảnh nháp', [
            'user_id' => Auth::id(),
            'requested' => $relative,
            'deleted' => $deleted,
        ]);

        return $this->apiResponse(true, 'Xóa thành công', [
            'path' => '/storage/'.$relative,
        ]);
    }

    /**
     * Xoá file upload nháp KÈM file anh em của nó.
     *
     * Ảnh đơn luôn đi theo CẶP: `{base}.{ext}` (ảnh gốc, thứ máy upscale ở xưởng
     * cần) và `{base}_preview.webp` (bản nhẹ ≤1600px cho app hiển thị). Trước
     * 2026-08-20 hàm huỷ chỉ xoá đúng đường dẫn nhận được — mà app khách gửi
     * đường dẫn PREVIEW, nên ảnh gốc thành mồ côi rồi `storage:cleanup-public`
     * dọn nốt sau 1 giờ (guard `hasSiblingPreview` không còn preview để mà giữ).
     * Form nào còn ôm URL preview đã chết thì đơn tạo ra trỏ vào file không tồn
     * tại — đúng đơn 2600LC.
     *
     * So tên file CHÍNH XÁC chứ không phải "bắt đầu bằng": cùng thư mục thì
     * `1.jpg` và `1_1.jpg` đều bắt đầu bằng "1", khớp lỏng là xoá nhầm ảnh khác.
     *
     * @return array<int, string> Đường dẫn (tương đối public disk) đã xoá được.
     */
    private function deleteUploadWithSiblings(string $relative): array
    {
        $disk = Storage::disk('public');
        $base = $this->uploadBaseName(basename($relative));
        $deleted = [];

        foreach ($disk->files(dirname($relative)) as $file) {
            if ($this->uploadBaseName(basename($file)) !== $base) {
                continue;
            }

            if ($disk->delete($file)) {
                $deleted[] = $file;
            }
        }

        return $deleted;
    }

    /**
     * Tên gốc dùng chung của một cặp ảnh: `abc.jpg` và `abc_preview.webp` → `abc`.
     */
    private function uploadBaseName(string $filename): string
    {
        if (str_ends_with($filename, '_preview.webp')) {
            return substr($filename, 0, -strlen('_preview.webp'));
        }

        return pathinfo($filename, PATHINFO_FILENAME);
    }

    /**
     * Chủ sở hữu ảnh phía khách = chính người đang đăng nhập.
     *
     * Admin đặt đơn hộ dùng OrderUploadController (Modules/Admin) để truyền
     * khách hàng đích vào cùng service này.
     */
    private function currentOwner(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
