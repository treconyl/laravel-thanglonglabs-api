<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class ImageController extends Controller
{
    private function normalizeStoragePaths(mixed $data): mixed
    {
        if (is_string($data)) {
            $path = parse_url($data, PHP_URL_PATH) ?: $data;
            $path = str_replace('/public/storage/', '/storage/', $path);
            $path = preg_replace('#^public/storage/#', 'storage/', ltrim($path, '/'));
            if (! Str::startsWith($path, '/')) {
                $path = '/'.$path;
            }

            return $path;
        }

        if (is_array($data)) {
            return array_map(fn ($v) => $this->normalizeStoragePaths($v), $data);
        }

        if (is_object($data)) {
            foreach ($data as $k => $v) {
                $data->{$k} = $this->normalizeStoragePaths($v);
            }

            return $data;
        }

        return $data;
    }

    public function upload(Request $request): JsonResponse
    {
        $file = $request->file('image');
        if ($file) {
            try {
                $path = $this->storeUploadFile($file, (string) $request->input('folder', 'uploads'));

                return $this->apiResponse(true, 'Tải ảnh lên thành công', '/storage/'.$path);
            } catch (Throwable $exception) {
                Log::error('image_upload_error', ['error' => $exception->getMessage()]);

                return $this->apiResponse(false, $exception->getMessage());
            }
        }

        $image = $request->input('image');

        try {
            if (empty($image)) {
                return $this->apiResponse(false, 'Cần có đường dẫn ảnh');
            }

            $image = $this->normalizeStoragePaths($image);
            Log::info('image_output', ['image' => $image]);

            return $this->apiResponse(true, 'Tải ảnh lên thành công', $image);
        } catch (Throwable $exception) {
            Log::error('image_upload_error', ['error' => $exception->getMessage()]);

            return $this->apiResponse(false, $exception->getMessage());
        }
    }

    private function storeUploadFile(UploadedFile $file, string $folder): string
    {
        // Tài sản catalog của admin (frame_types, products, posts, settings...) là
        // dữ liệu dùng chung, KHÔNG thuộc về cá nhân ai. Vì vậy nằm dưới prefix cố
        // định "admin/" theo loại nội dung, KHÔNG dùng tên người upload
        // (storageFolderSlug chỉ hợp cho ảnh đơn hàng của từng khách).
        // Prefix "admin/" cũng được CleanupPublicStorage bảo vệ khỏi bị dọn.
        $safeFolder = Str::slug($folder, '_');
        $safeFolder = $safeFolder !== '' ? $safeFolder : 'uploads';

        $now = now();
        $monthFolder = $now->format('FY');
        $dayFolder = $now->format('d');

        // The public disk serves files by extension, so it comes from the bytes and never allows svg: an svg
        // (or any bytes named `.svg`) would run script on the api origin. Unidentified bytes keep the client's
        // extension, which must still be a raster format.
        $mime = strtolower((string) $file->getMimeType());
        $extension = $mime === 'application/octet-stream'
            ? strtolower(trim((string) $file->getClientOriginalExtension()))
            : strtolower((string) $file->guessExtension());
        $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'psd', 'tif', 'tiff', 'ico', 'heic', 'heif', 'avif'];
        if (! in_array($extension, $allowedExtensions, true)) {
            throw new \RuntimeException('Định dạng tệp không hợp lệ. Chỉ chấp nhận file ảnh.');
        }

        if ($mime !== '' && ! str_starts_with($mime, 'image/') && ! in_array($mime, ['application/octet-stream', 'application/x-photoshop'], true)) {
            throw new \RuntimeException('Loại tệp (MIME) không hợp lệ. Chỉ chấp nhận file ảnh.');
        }

        $baseName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeBaseName = Str::slug($baseName, '_');
        $safeBaseName = $safeBaseName !== '' ? $safeBaseName : 'upload';
        $filename = $safeBaseName.'.'.$extension;

        $directory = 'admin/'.$safeFolder.'/'.$monthFolder.'/'.$dayFolder;

        $suffix = 0;
        while (Storage::disk('public')->exists($directory.'/'.$filename)) {
            $suffix++;
            $filename = $safeBaseName.'_'.$suffix.($extension ? '.'.$extension : '');
        }

        return $file->storeAs($directory, $filename, 'public');
    }

    public function uploads(Request $request): JsonResponse
    {
        $images = $request->input('images', $request->input('files'));

        try {
            if (empty($images)) {
                return $this->apiResponse(false, 'Cần có danh sách đường dẫn ảnh');
            }

            $images = $this->normalizeStoragePaths($images);
            Log::info('images_output', ['images' => $images]);

            return $this->apiResponse(true, 'Tải ảnh lên thành công', $images);
        } catch (Throwable $exception) {
            Log::error('images_upload_error', ['error' => $exception->getMessage()]);

            return $this->apiResponse(false, $exception->getMessage());
        }
    }
}
