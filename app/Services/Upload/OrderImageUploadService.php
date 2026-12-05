<?php

namespace App\Services\Upload;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use RuntimeException;
use Throwable;

/**
 * Lưu ảnh tải lên vào thư mục nháp của KHÁCH (`User::draftFolder()`) trên disk `public`.
 *
 * Tách ra từ `Modules\User\Http\Controllers\UploadController` để hai đầu vào
 * dùng chung đúng một logic:
 * - khách tự đặt đơn  → `POST /v1/user/upload`
 * - admin đặt đơn hộ  → `POST /v1/admin/orders/upload`
 *
 * Nhờ nhận `User $owner` thay vì `Auth::user()`, ảnh admin tải hộ vẫn nằm trong
 * thư mục nháp của KHÁCH chứ không phải của admin đang đăng nhập.
 *
 * KHÔNG dùng `ImageController::storeUploadFile()` (prefix `admin/`) cho ảnh đơn
 * hàng: prefix đó được `CleanupPublicStorage` bảo vệ tuyệt đối nên ảnh của đơn
 * bỏ dở sẽ nằm lại vĩnh viễn trên đĩa, và nhánh đó cũng không sinh preview.
 */
class OrderImageUploadService
{
    /**
     * Ngưỡng bỏ qua việc tạo preview (số điểm ảnh) — chặn PHP OOM khi giải mã
     * ảnh siêu lớn. Ảnh vượt ngưỡng dùng thẳng file gốc.
     */
    private const MAX_PREVIEW_PIXELS = 50000000;

    /** Stored extensions, as guessed from content. HEIC/HEIF: the walk-in page accepts phone photos. */
    private const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'psd', 'webp', 'tif', 'tiff', 'heic', 'heif'];

    /**
     * Lưu một tệp và trả về đường dẫn TƯƠNG ĐỐI trên disk `public`
     * (chưa có tiền tố `/storage/` — controller tự ghép khi trả về client).
     *
     * Ba hợp đồng bắt buộc giữ nguyên:
     * 1. Trả về CHUỖI đường dẫn, không phải object.
     * 2. Với `folder = orders` + ảnh jpg/jpeg/png/webp: sinh thêm bản
     *    `{base}_preview.webp` và TRẢ VỀ ĐƯỜNG DẪN PREVIEW —
     *    `OrderCreationService::moveOrderItemImages()` phân biệt ảnh gốc với
     *    ảnh preview bằng đúng hậu tố `_preview.webp`.
     * 3. `subfolder = covers` dành cho ảnh bìa album — backend nhận diện bìa
     *    bằng chuỗi `/covers/` trong URL tạm, nên đường dẫn phải chứa segment này.
     *
     * 4. Tải lên cùng một tấm ảnh nhiều lần chỉ giữ ĐÚNG MỘT bản BYTE trên đĩa,
     *    nhưng MỖI lần tải vẫn nhận một đường dẫn CỦA RIÊNG NÓ — liên kết cứng
     *    (hard link) tới cùng inode, không chép byte nào — và bật `$reused`.
     *    Đừng "tối ưu" thành trả lại chung một đường dẫn: xem `linkExistingUpload()`.
     *
     * @param  User|null  $owner  Chủ sở hữu ảnh (khách). Null → thư mục `guest`.
     * @param  bool|null  $reused  Ghi ra `true` khi nội dung đã có sẵn trên đĩa và lượt
     *                             này chỉ tạo liên kết cứng thay vì ghi bản mới. Mỗi
     *                             lượt đã có tên riêng nên xoá đường dẫn trả về không
     *                             còn cướp ảnh của lượt khác; cờ giữ lại để caller
     *                             biết lượt này không ghi thêm byte nào
     *                             (xem `UploadController::upload()`).
     *
     * @throws RuntimeException khi không ghi được tệp xuống disk
     */
    public function store(
        UploadedFile $file,
        ?User $owner,
        string $folder = 'uploads',
        ?string $subfolder = null,
        ?bool &$reused = null
    ): string {
        $reused = false;

        $safeUser = $owner instanceof User ? $owner->draftFolder() : 'guest';

        $safeFolder = Str::slug($folder, '_');
        $safeFolder = $safeFolder !== '' ? $safeFolder : 'uploads';
        $safeSubfolder = Str::slug((string) $subfolder, '_');

        $now = now();
        $monthFolder = $now->format('FY');
        $dayFolder = $now->format('d');

        $baseName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeBaseName = Str::slug($baseName, '_');
        $safeBaseName = $safeBaseName !== '' ? $safeBaseName : 'upload';
        // Extension from the bytes, never from the client's name: the public disk serves files by extension
        // and `mimes:` only sniffs content, so JPEG bytes named `x.html` used to come back as text/html.
        $extension = strtolower((string) $file->guessExtension());
        if (! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            throw new RuntimeException('Chỉ nhận tệp ảnh (JPG, PNG, PSD, WEBP, TIFF, HEIC).');
        }

        $directory = $safeUser.'/'.$safeFolder.'/'.$monthFolder.'/'.$dayFolder;

        if ($safeSubfolder !== '') {
            $directory = $safeUser.'/'.$monthFolder.'/'.$dayFolder.'/'.$safeSubfolder;
        }

        // Vân tay nội dung nhét thẳng vào tên file. Trước đây chỗ này là vòng lặp
        // `_1`, `_2`… chỉ so TÊN, nên khách xếp cùng một tấm vào nhiều trang album
        // (frontend tải lên mỗi ô một lần) đẻ ra ngần ấy bản gốc y hệt từng byte —
        // quét đĩa 09/09/2026: 2.044 file thừa = 14,55 GB trên tổng 26,77 GB ảnh
        // nháp, có tấm tới 17 bản. So theo tên KHÔNG đủ: cùng tấm ảnh còn vào dưới
        // tên gốc khác hẳn (`20x25_4.jpg` và `333331596_1.jpg` cùng md5), nên khoá
        // phải là nội dung.
        $contentHash = md5_file($file->getRealPath());
        $contentHash = is_string($contentHash) ? substr($contentHash, 0, 12) : '';

        // Khoa file muc OS theo (directory + contentHash/safeBaseName) de chong race condition
        // khi FilePond tai song song (maxParallelUploads=2) cac ban nhan (=2, =3, =4...) cua cung 1 tam anh.
        $lockDir = sys_get_temp_dir().'/workshop_upload_locks';
        if (! is_dir($lockDir)) {
            @mkdir($lockDir, 0777, true);
        }
        $lockKey = md5($directory.'|'.($contentHash !== '' ? $contentHash : $safeBaseName));
        $lockFp = @fopen($lockDir.'/'.$lockKey.'.lock', 'c+');
        if (is_resource($lockFp)) {
            @flock($lockFp, LOCK_EX);
        }

        try {

            // Không hash được (file tạm lỗi) thì quay về hành vi cũ: thà ghi thừa một
            // bản còn hơn ghi đè nhầm lên ảnh của tấm khác.
            if ($contentHash === '') {
                $filename = $safeBaseName.'.'.$extension;

                $suffix = 0;
                while (Storage::disk('public')->exists($directory.'/'.$filename)) {
                    $suffix++;
                    $filename = $safeBaseName.'_'.$suffix.'.'.$extension;
                }
            } else {
                $filename = $this->uniqueHashedFilename($directory, $safeBaseName, $contentHash, $extension);

                $existing = $this->findOriginalByContentHash($directory, $contentHash);
                if ($existing !== null) {
                    $linked = $this->linkExistingUpload($existing, $directory.'/'.$filename);
                    if ($linked !== null) {
                        $reused = true;

                        return $linked;
                    }

                    // Không tạo được liên kết cứng ⇒ lưu một bản riêng như trước 09/09: tốn
                    // đĩa hơn, nhưng lượt tải này vẫn có đường dẫn CỦA RIÊNG NÓ. Tính lại tên
                    // vì lượt tải song song có thể vừa chiếm đúng tên này — ghi đè lên nó là
                    // ghi xuyên qua inode mà mọi liên kết khác đang dùng chung.
                    Log::warning('[OrderImageUploadService] Không tạo được liên kết cứng, lưu bản riêng', [
                        'existing' => $existing,
                        'filename' => $filename,
                    ]);

                    $filename = $this->uniqueHashedFilename($directory, $safeBaseName, $contentHash, $extension);
                }
            }

            $path = $file->storeAs($directory, $filename, 'public');

            // storeAs() trả về false khi lưu thất bại (đĩa đầy, quyền ghi, file tạm
            // rỗng...). Nếu không chặn, $path=false bị ép thành "" rồi lọt xuống
            // generateWebpPreview() → Intervention đọc thư mục gốc → "Unable to decode
            // input". Dừng sớm với thông báo rõ ràng thay vì lỗi giải mã khó hiểu.
            if ($path === false) {
                Log::error('[OrderImageUploadService] storeAs failed', [
                    'directory' => $directory,
                    'filename' => $filename,
                    'original_name' => $file->getClientOriginalName(),
                    'size' => $file->getSize(),
                ]);

                throw new RuntimeException('Không lưu được tệp tải lên. Vui lòng thử lại.');
            }

            // Chỉ ảnh đơn hàng mới cần preview.
            if ($safeFolder === 'orders' || $folder === 'orders') {
                $ext = strtolower($extension);
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'psd', 'tif', 'tiff', 'bmp'])) {
                    $previewFilename = pathinfo($filename, PATHINFO_FILENAME).'_preview.webp';
                    $previewPath = $directory.'/'.$previewFilename;

                    if ($this->generateWebpPreview($path, $previewPath)) {
                        return $previewPath;
                    }
                }
            }

            return $path;
        } finally {
            if (is_resource($lockFp)) {
                @flock($lockFp, LOCK_UN);
                @fclose($lockFp);
            }
        }
    }

    /**
     * Cho lượt tải này một đường dẫn RIÊNG trỏ về đúng bản đã có: LIÊN KẾT CỨNG
     * (hard link) tới cùng inode, đĩa không tốn thêm byte nào.
     *
     * Vì sao KHÔNG trả lại chung đường dẫn cũ (bản 09/09 làm vậy, 11/09 phải sửa):
     * - Ô tải ảnh của CẢ HAI frontend (admin `OrderImageUploader`, khách
     *   `ImageUploader`) gộp URL trùng trong `buildUploadedUrls` ⇒ hiện 10 thẻ "Tải
     *   lên thành công" mà chỉ đếm số tấm KHÁC NHAU. Ca thật 11/09/2026: admin tải 10
     *   tờ album cho shop ROMANTIC, 5 tấm trùng nội dung 5 tấm kia ⇒ form báo
     *   "5/10 tờ — còn thiếu 5 tờ", không gửi được đơn.
     * - `OrderCreationService::sortImagesByOriginalName()` đánh số tờ theo TÊN file
     *   nháp — chung đường dẫn thì tấm sau mang tên tấm trước, tờ trùng bị dồn lên
     *   nằm cạnh nhau.
     * - `UploadController::destroy()` xoá theo đường dẫn — khách gỡ một thẻ là xoá
     *   luôn file mà thẻ trùng kia đang trỏ vào, tạo đơn báo "ảnh không còn".
     *
     * Trả về đúng LOẠI đường dẫn lần tải đầu đã trả (preview nếu có, không thì bản
     * gốc — hợp đồng số 2). Hỏng ở bất kỳ bước nào ⇒ gỡ phần đã tạo, trả null để
     * `store()` rơi về lưu bản riêng.
     */
    private function linkExistingUpload(string $existingOriginal, string $newOriginal): ?string
    {
        $disk = Storage::disk('public');

        if (! $this->hardLink($existingOriginal, $newOriginal)) {
            return null;
        }

        // Lần tải đầu không dựng được preview (ảnh >50MP, PSD…) thì lần này cũng không.
        $existingPreview = dirname($existingOriginal).'/'.pathinfo($existingOriginal, PATHINFO_FILENAME).'_preview.webp';
        if (! $disk->exists($existingPreview)) {
            return $newOriginal;
        }

        $newPreview = dirname($newOriginal).'/'.pathinfo($newOriginal, PATHINFO_FILENAME).'_preview.webp';
        if (! $this->hardLink($existingPreview, $newPreview)) {
            $disk->delete($newOriginal);

            return null;
        }

        return $newPreview;
    }

    /**
     * `link()` trên disk `public` (local, ext4). `protected` để test ép được nhánh dự
     * phòng khi hệ tệp không cho liên kết cứng.
     */
    protected function hardLink(string $from, string $to): bool
    {
        try {
            $disk = Storage::disk('public');

            return @link($disk->path($from), $disk->path($to));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * `{tên}_{vân tay}.{đuôi}`, trùng thì `{tên}_{n}_{vân tay}.{đuôi}`. Số đếm chen
     * TRƯỚC vân tay để `_{vân tay}.` luôn đứng sát đuôi file — `findOriginalByContentHash()`
     * dò đúng chuỗi đó, kể cả khi bản đầu đã bị dọn mà liên kết `_1_` còn lại. Né cả
     * tên có preview mồ côi: dựng preview mới lên đó là ghi xuyên qua inode dùng chung.
     */
    private function uniqueHashedFilename(string $directory, string $safeBaseName, string $contentHash, string $extension): string
    {
        $disk = Storage::disk('public');
        $suffix = $extension ? '.'.$extension : '';

        $filename = $safeBaseName.'_'.$contentHash.$suffix;
        $counter = 0;
        while ($disk->exists($directory.'/'.$filename)
            || $disk->exists($directory.'/'.pathinfo($filename, PATHINFO_FILENAME).'_preview.webp')) {
            $counter++;
            $filename = $safeBaseName.'_'.$counter.'_'.$contentHash.$suffix;
        }

        return $filename;
    }

    /**
     * Tìm bản GỐC đã tải lên trước đó có CÙNG nội dung trong thư mục, dựa vào vân tay
     * 12 ký tự nằm trong tên file.
     */
    private function findOriginalByContentHash(string $directory, string $contentHash): ?string
    {
        $disk = Storage::disk('public');

        if (! $disk->exists($directory)) {
            return null;
        }

        // Vân tay đứng ngay trước phần mở rộng nên chuỗi này chỉ khớp bản GỐC;
        // preview mang dạng `..._{hash}_preview.webp` nên không lọt vào đây.
        $token = '_'.$contentHash.'.';

        foreach ($disk->files($directory) as $candidate) {
            if (str_contains(basename($candidate), $token)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Sinh bản WebP nén nhỏ cạnh file gốc. Trả về false khi bỏ qua/thất bại —
     * lúc đó caller dùng thẳng file gốc.
     */
    public function generateWebpPreview(
        string $originalPath,
        string $previewPath,
        int $maxWidth = 1600,
        int $maxHeight = 1600,
        int $quality = 50
    ): bool {
        $absoluteOriginal = Storage::disk('public')->path($originalPath);
        $absolutePreview = Storage::disk('public')->path($previewPath);

        if (! file_exists($absoluteOriginal)) {
            return false;
        }

        $previewDir = dirname($absolutePreview);
        if (! file_exists($previewDir)) {
            @mkdir($previewDir, 0755, true);
        }

        $ext = strtolower((string) pathinfo($absoluteOriginal, PATHINFO_EXTENSION));
        $fileSize = (int) (@filesize($absoluteOriginal) ?: 0);

        // File PSD/TIFF/BMP hoặc file nặng >30MB / >50MP: dùng Python Pillow (draft mode, không tốn RAM PHP)
        if (in_array($ext, ['psd', 'tif', 'tiff', 'bmp'], true) || $fileSize > 30 * 1024 * 1024) {
            return $this->generateWebpPreviewViaCli($absoluteOriginal, $absolutePreview, $maxWidth, $maxHeight, $quality);
        }

        try {
            @ini_set('memory_limit', '1024M');

            $info = @getimagesize($absoluteOriginal);
            if ($info) {
                $width = (int) $info[0];
                $height = (int) $info[1];
                if ($width * $height > self::MAX_PREVIEW_PIXELS) {
                    return $this->generateWebpPreviewViaCli($absoluteOriginal, $absolutePreview, $maxWidth, $maxHeight, $quality);
                }
            }

            $manager = new ImageManager(new Driver);
            $image = $manager->read($absoluteOriginal);

            // Scale down if larger
            $image->scale($maxWidth, $maxHeight);

            // Encode to WebP (quality = 50%)
            $encoded = $image->toWebp($quality);

            $result = file_put_contents($absolutePreview, (string) $encoded) !== false;

            unset($image);
            unset($manager);
            unset($encoded);
            gc_collect_cycles();

            if ($result && file_exists($absolutePreview) && filesize($absolutePreview) > 0) {
                return true;
            }
        } catch (Throwable $e) {
            Log::warning('[OrderImageUploadService] GD preview failed, falling back to CLI', [
                'original' => $originalPath,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->generateWebpPreviewViaCli($absoluteOriginal, $absolutePreview, $maxWidth, $maxHeight, $quality);
    }

    private function generateWebpPreviewViaCli(
        string $absoluteOriginal,
        string $absolutePreview,
        int $maxWidth = 1600,
        int $maxHeight = 1600,
        int $quality = 50
    ): bool {
        try {
            $script = '/usr/local/bin/workshop_make_webp_preview.py';
            if (! is_file($script)) {
                return false;
            }

            $cmd = sprintf(
                '/usr/bin/python3 %s %s %s %d %d %d 2>&1',
                escapeshellarg($script),
                escapeshellarg($absoluteOriginal),
                escapeshellarg($absolutePreview),
                $maxWidth,
                $maxHeight,
                $quality
            );

            $output = [];
            $code = 1;
            @exec($cmd, $output, $code);

            if ($code === 0 && file_exists($absolutePreview) && filesize($absolutePreview) > 0) {
                return true;
            }

            Log::error('[OrderImageUploadService] CLI preview generation failed', [
                'original' => $absoluteOriginal,
                'exit_code' => $code,
                'output' => implode("\n", $output),
            ]);
        } catch (Throwable $e) {
            Log::error('[OrderImageUploadService] CLI preview exception', [
                'original' => $absoluteOriginal,
                'error' => $e->getMessage(),
            ]);
        }

        return false;
    }
}
