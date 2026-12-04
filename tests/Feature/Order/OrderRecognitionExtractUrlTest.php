<?php

use App\Services\OrderRecognitionService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * Ghim lại sự cố 21/08/2026: service POST vào `{base}/extract` trong khi FastAPI ở xưởng
 * chỉ nhận `POST /api/extract`. Dịch vụ có catch-all GET phục vụ UI Next.js nên Starlette
 * trả 405 "Method Not Allowed" thay vì 404 — lỗi trông như sai method chứ không như sai
 * đường dẫn, và `GenerateOrderRecognitionArtifactsJob` chết 20–450 lần MỖI NGÀY trong nhiều
 * tháng mà không ai lần ra.
 *
 * Test cũ không bắt được vì chính nó `Http::fake('…:8011/extract')` rồi assert URL đó —
 * bộ test xanh chứng nhận cho một URL hỏng. Vì vậy phép kiểm ở đây phải soi **URL thật đã
 * bắn đi**, không được mock ở tầng cao hơn.
 */
function recognitionTempImage(): string
{
    $path = tempnam(sys_get_temp_dir(), 'recognition-').'.jpg';
    file_put_contents($path, 'fake-image-bytes');

    return $path;
}

function recognitionExtractPayload(): array
{
    return [
        'qr_payloads' => [],
        'image_fingerprint' => str_repeat('a', 16),
        'image_embedding' => [0.1, 0.2],
        'embedding_model' => 'google/siglip-base-patch16-224',
        'embedding_dimension' => 2,
        'photo_detected' => true,
    ];
}

it('gửi extract vào /api/extract chứ không phải /extract', function () {
    config()->set('services.recognition.url', 'http://127.0.0.1:8011');

    Http::fake([
        'http://127.0.0.1:8011/api/extract' => Http::response(recognitionExtractPayload()),
    ]);

    $path = recognitionTempImage();

    try {
        app(OrderRecognitionService::class)->extractFromAbsolutePath($path, 'anh.jpg');
    } finally {
        @unlink($path);
    }

    Http::assertSent(fn (Request $request) => $request->url() === 'http://127.0.0.1:8011/api/extract');
});

it('đổi được đường dẫn extract qua config khi dịch vụ dời route', function () {
    config()->set('services.recognition.url', 'http://127.0.0.1:8011');
    config()->set('services.recognition.extract_path', 'v2/extract');

    Http::fake([
        'http://127.0.0.1:8011/v2/extract' => Http::response(recognitionExtractPayload()),
    ]);

    $path = recognitionTempImage();

    try {
        app(OrderRecognitionService::class)->extractFromAbsolutePath($path, 'anh.jpg');
    } finally {
        @unlink($path);
    }

    Http::assertSent(fn (Request $request) => $request->url() === 'http://127.0.0.1:8011/v2/extract');
});

it('báo lỗi kèm HTTP status và URL khi dịch vụ từ chối route', function () {
    config()->set('services.recognition.url', 'http://127.0.0.1:8011');

    Http::fake([
        'http://127.0.0.1:8011/api/extract' => Http::response(['detail' => 'Method Not Allowed'], 405),
    ]);

    $path = recognitionTempImage();

    try {
        expect(fn () => app(OrderRecognitionService::class)->extractFromAbsolutePath($path, 'anh.jpg'))
            ->toThrow(
                RuntimeException::class,
                'Recognition service error: Method Not Allowed (HTTP 405 tại http://127.0.0.1:8011/api/extract)'
            );
    } finally {
        @unlink($path);
    }
});

it('không vỡ khi FastAPI trả detail dạng mảng (lỗi validate 422)', function () {
    config()->set('services.recognition.url', 'http://127.0.0.1:8011');

    Http::fake([
        'http://127.0.0.1:8011/api/extract' => Http::response([
            'detail' => [
                ['type' => 'missing', 'loc' => ['body', 'file'], 'msg' => 'Field required'],
            ],
        ], 422),
    ]);

    $path = recognitionTempImage();

    try {
        expect(fn () => app(OrderRecognitionService::class)->extractFromAbsolutePath($path, 'anh.jpg'))
            ->toThrow(RuntimeException::class);

        try {
            app(OrderRecognitionService::class)->extractFromAbsolutePath($path, 'anh.jpg');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())
                ->toContain('Field required')
                ->toContain('HTTP 422');
        }
    } finally {
        @unlink($path);
    }
});
