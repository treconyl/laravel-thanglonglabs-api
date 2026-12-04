<?php

namespace App\Services;

use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class OrderRecognitionService
{
    private string $baseUrl;

    private string $extractPath;

    private int $timeout;

    private float $minConfidence;

    private float $manualReviewConfidence;

    private float $manualReviewMargin;

    /**
     * @var array<int, int>|null
     */
    private static ?array $popcountTable = null;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.recognition.url', 'http://127.0.0.1:8011'), '/');
        $this->extractPath = '/'.ltrim((string) config('services.recognition.extract_path', '/api/extract'), '/');
        $this->timeout = (int) config('services.recognition.timeout', 30);
        $this->minConfidence = (float) config('services.recognition.min_confidence', 0.70);
        $this->manualReviewConfidence = (float) config('services.recognition.manual_review_confidence', 0.9);
        $this->manualReviewMargin = (float) config('services.recognition.manual_review_margin', 0.03);
    }

    /**
     * @return array{qr_payloads: array<int, string>, image_fingerprint: ?string, image_embedding: array<int, float>, embedding_model: ?string, embedding_dimension: ?int, width: ?int, height: ?int, normalized_width: ?int, normalized_height: ?int, photo_detected: bool, normalization_mode: ?string, normalized_preview_data_url: ?string, local_query_path?: ?string, query_orientation?: ?string}
     */
    public function extractFromUploadedFile(UploadedFile $file, int $rotateDeg = 0): array
    {
        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
            throw new RuntimeException('Không thể đọc file ảnh để nhận diện.');
        }

        $rotateDeg = in_array($rotateDeg, [90, 180, 270], true) ? $rotateDeg : 0;
        $prepared = $this->prepareImageForExtract($realPath, 'query', $rotateDeg);
        $pathToSend = $prepared['output_path'] ?? $realPath;

        $stream = fopen($pathToSend, 'r');
        if ($stream === false) {
            if (isset($prepared['output_path']) && is_string($prepared['output_path'])) {
                @unlink($prepared['output_path']);
            }
            throw new RuntimeException('Không thể đọc file ảnh để nhận diện.');
        }

        try {
            $result = $this->sendExtractRequest($stream, $file->getClientOriginalName() ?: 'recognition-upload');
            $result['local_query_path'] = $realPath;
            $result['rotate_deg'] = $rotateDeg;
            if (! empty($prepared['orientation'])) {
                $result['query_orientation'] = (string) $prepared['orientation'];
            }
            if (! empty($prepared['normalized_preview_data_url'])) {
                $result['normalized_preview_data_url'] = (string) $prepared['normalized_preview_data_url'];
            }

            return $result;
        } finally {
            // Guzzle closes a multipart stream itself when the request fails.
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (isset($prepared['output_path']) && is_string($prepared['output_path'])) {
                @unlink($prepared['output_path']);
            }
        }
    }

    /**
     * @return array{qr_payloads: array<int, string>, image_fingerprint: ?string, image_embedding: array<int, float>, embedding_model: ?string, embedding_dimension: ?int, width: ?int, height: ?int, normalized_width: ?int, normalized_height: ?int, photo_detected: bool, normalization_mode: ?string, normalized_preview_data_url: ?string}
     */
    public function extractFromAbsolutePath(string $absolutePath, ?string $filename = null): array
    {
        $prepared = $this->prepareImageForExtract($absolutePath, 'index', 0);
        $pathToSend = $prepared['output_path'] ?? $absolutePath;

        $stream = fopen($pathToSend, 'r');
        if ($stream === false) {
            if (isset($prepared['output_path']) && is_string($prepared['output_path'])) {
                @unlink($prepared['output_path']);
            }
            throw new RuntimeException('Không thể đọc file ảnh nguồn để tạo artifact.');
        }

        try {
            return $this->sendExtractRequest($stream, $filename ?: basename($absolutePath));
        } finally {
            // Guzzle closes a multipart stream itself when the request fails.
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (isset($prepared['output_path']) && is_string($prepared['output_path'])) {
                @unlink($prepared['output_path']);
            }
        }
    }

    /**
     * Thu nhỏ ảnh quá khổ (>178MP DecompressionBomb) hoặc xoay ảnh truy vấn trước khi gửi sang 8011.
     *
     * @return array{output_path: string, orientation?: ?string, normalized_preview_data_url?: ?string}|null
     */
    private function prepareImageForExtract(string $sourcePath, string $mode = 'index', int $rotateDeg = 0): ?array
    {
        try {
            if (app()->runningUnitTests() || ! @is_file($sourcePath)) {
                return null;
            }

            $script = storage_path('app/workshop_photo_rerank.py');
            if (! @is_file($script)) {
                return null;
            }

            $fileSize = (int) @filesize($sourcePath);
            if ($fileSize < 512) {
                return null;
            }

            $needsPrepare = ($mode === 'query' && $rotateDeg > 0) || $fileSize > (3 * 1024 * 1024);
            if (! $needsPrepare && $mode === 'index') {
                $dims = @getimagesize($sourcePath);
                if (is_array($dims) && isset($dims[0], $dims[1])) {
                    $pixels = (int) $dims[0] * (int) $dims[1];
                    if ($pixels > 16_000_000 || max((int) $dims[0], (int) $dims[1]) > 4500) {
                        $needsPrepare = true;
                    }
                } elseif ($fileSize > 500_000) {
                    $needsPrepare = true;
                }
            }

            if (! $needsPrepare) {
                return null;
            }

            $tmpOut = tempnam(sys_get_temp_dir(), 'workshop-recog-').'.jpg';
            $cmd = sprintf(
                'python3 %s prepare --input %s --output %s --mode %s --rotate %d --max-side 1600 2>/dev/null',
                escapeshellarg($script),
                escapeshellarg($sourcePath),
                escapeshellarg($tmpOut),
                escapeshellarg($mode),
                $rotateDeg
            );

            $raw = @shell_exec($cmd);
            if (! is_string($raw) || trim($raw) === '' || ! @is_file($tmpOut) || (int) @filesize($tmpOut) < 100) {
                @unlink($tmpOut);

                return null;
            }

            $decoded = json_decode(trim($raw), true);
            if (! is_array($decoded) || empty($decoded['ok'])) {
                @unlink($tmpOut);

                return null;
            }

            return [
                'output_path' => $tmpOut,
                'orientation' => isset($decoded['orientation']) ? (string) $decoded['orientation'] : null,
                'normalized_preview_data_url' => isset($decoded['normalized_preview_data_url'])
                    ? (string) $decoded['normalized_preview_data_url']
                    : null,
            ];
        } catch (\Throwable $e) {
            Log::warning('[OrderRecognition] prepareImageForExtract skipped: '.$e->getMessage());

            return null;
        }
    }

    /**
     * @param  Collection<int, OrderItemPhoto>  $candidatePhotos
     * @return array{
     *     match: array{photo: OrderItemPhoto, confidence: float, needs_manual_review: bool, match_method: string}|null,
     *     diagnostics: array<string, mixed>
     * }
     */
    public function matchImageWithDiagnostics(array $artifact, Collection $candidatePhotos, int $topLimit = 12): array
    {
        $scored = $candidatePhotos
            ->map(function (OrderItemPhoto $photo) use ($artifact) {
                $hashScore = $this->calculateHashSimilarity(
                    $artifact['image_fingerprint'] ?? null,
                    $photo->image_fingerprint
                );
                $rawEmbeddingScore = $this->calculateRawEmbeddingSimilarity(
                    $artifact['image_embedding'] ?? [],
                    $photo->image_embedding ?? []
                );
                $embeddingScore = $this->calibrateEmbeddingScore(
                    $rawEmbeddingScore,
                    count($artifact['image_embedding'] ?? [])
                );

                if ($hashScore === null && $embeddingScore === null) {
                    return null;
                }

                $confidence = 0.0;
                $matchMethod = 'image_siglip';

                if ($embeddingScore !== null) {
                    $confidence = $embeddingScore;
                    if ($hashScore !== null) {
                        $confidence = ($embeddingScore * 0.88) + ($hashScore * 0.12);
                        $matchMethod = 'image_siglip_hybrid';
                    }
                } elseif ($hashScore !== null) {
                    $confidence = $hashScore;
                    $matchMethod = 'image_fingerprint';
                }

                return [
                    'photo' => $photo,
                    'confidence' => $confidence,
                    'hash_score' => $hashScore,
                    'embedding_score' => $embeddingScore,
                    'raw_embedding_score' => $rawEmbeddingScore,
                    'siglip_score' => $embeddingScore,
                    'match_method' => $matchMethod,
                ];
            })
            ->filter()
            ->sortByDesc('confidence')
            ->values();

        if ($scored->isEmpty()) {
            return [
                'match' => null,
                'diagnostics' => [
                    'candidate_count' => $candidatePhotos->count(),
                    'scored_count' => 0,
                    'failure_reason' => 'no_comparable_artifacts',
                    'min_confidence' => $this->minConfidence,
                    'manual_review_confidence' => $this->manualReviewConfidence,
                    'manual_review_margin' => $this->manualReviewMargin,
                    'embedding_model' => $artifact['embedding_model'] ?? null,
                    'embedding_dimension' => $artifact['embedding_dimension'] ?? null,
                ],
            ];
        }

        $best = $scored->first();
        $runnerUp = $scored->get(1);
        $bestConfidence = (float) ($best['confidence'] ?? 0.0);

        $diagnostics = [
            'candidate_count' => $candidatePhotos->count(),
            'scored_count' => $scored->count(),
            'best_photo_id' => $best['photo']->id ?? null,
            'best_code' => $best['photo']->code ?? null,
            'best_confidence' => round($bestConfidence, 4),
            'best_hash_score' => isset($best['hash_score']) ? round((float) $best['hash_score'], 4) : null,
            'best_embedding_score' => isset($best['embedding_score']) ? round((float) $best['embedding_score'], 4) : null,
            'best_siglip_score' => isset($best['siglip_score']) ? round((float) $best['siglip_score'], 4) : null,
            'runner_up_photo_id' => $runnerUp['photo']->id ?? null,
            'runner_up_confidence' => isset($runnerUp['confidence']) ? round((float) $runnerUp['confidence'], 4) : null,
            'min_confidence' => $this->minConfidence,
            'manual_review_confidence' => $this->manualReviewConfidence,
            'manual_review_margin' => $this->manualReviewMargin,
            'embedding_model' => $artifact['embedding_model'] ?? null,
            'embedding_dimension' => $artifact['embedding_dimension'] ?? null,
            'top_candidates' => $scored->take(max(3, $topLimit))->map(static function (array $candidate) {
                return [
                    'photo_id' => $candidate['photo']->id ?? null,
                    'code' => $candidate['photo']->code ?? null,
                    'confidence' => round((float) ($candidate['confidence'] ?? 0.0), 4),
                    'hash_score' => isset($candidate['hash_score']) ? round((float) $candidate['hash_score'], 4) : null,
                    'embedding_score' => isset($candidate['embedding_score']) ? round((float) $candidate['embedding_score'], 4) : null,
                    'raw_embedding_score' => isset($candidate['raw_embedding_score']) ? round((float) $candidate['raw_embedding_score'], 4) : null,
                    'siglip_score' => isset($candidate['siglip_score']) ? round((float) $candidate['siglip_score'], 4) : null,
                    'match_method' => $candidate['match_method'] ?? null,
                ];
            })->values()->all(),
        ];

        if ($bestConfidence < $this->minConfidence) {
            return [
                'match' => null,
                'diagnostics' => [
                    ...$diagnostics,
                    'failure_reason' => 'confidence_below_threshold',
                ],
            ];
        }

        $margin = $runnerUp ? $bestConfidence - (float) $runnerUp['confidence'] : 1.0;
        $needsManualReview = $bestConfidence < $this->manualReviewConfidence
            || $margin < $this->manualReviewMargin;

        return [
            'match' => [
                'photo' => $best['photo'],
                'confidence' => round($bestConfidence, 4),
                'needs_manual_review' => $needsManualReview,
                'match_method' => (string) $best['match_method'],
            ],
            'diagnostics' => [
                ...$diagnostics,
                'margin' => round($margin, 4),
                'needs_manual_review' => $needsManualReview,
                'failure_reason' => null,
            ],
        ];
    }

    /**
     * Tầng 2 (2-Pass Visual Rerank): Đối chiếu trực tiếp bố cục màu LAB + Sobel + pHash + ORB Homography
     * giữa ảnh truy vấn (đã cắt mép bo góc) và danh sách ảnh ứng viên trên ổ đĩa VPS.
     *
     * @param  Collection<int, OrderItemPhoto>  $candidatePhotos
     * @param  callable(OrderItemPhoto): (?string)  $resolveLocalPath
     * @return array{
     *     match: array{photo: OrderItemPhoto, confidence: float, needs_manual_review: bool, match_method: string}|null,
     *     diagnostics: array<string, mixed>,
     *     normalized_preview_data_url?: ?string,
     *     query_orientation?: ?string
     * }
     */
    public function rerankShortlistWithVisualFeatures(
        array $artifact,
        Collection $candidatePhotos,
        callable $resolveLocalPath,
        int $topLimit = 12
    ): array {
        $baseEvaluated = $this->matchImageWithDiagnostics($artifact, $candidatePhotos, max(36, $topLimit));

        if (app()->runningUnitTests() || $candidatePhotos->isEmpty()) {
            $baseEvaluated['diagnostics']['top_candidates'] = array_slice(
                $baseEvaluated['diagnostics']['top_candidates'] ?? [],
                0,
                $topLimit
            );

            return $baseEvaluated;
        }

        $queryPath = $artifact['local_query_path'] ?? null;
        $script = storage_path('app/workshop_photo_rerank.py');
        try {
            if (! is_string($queryPath) || ! @is_file($queryPath) || ! @is_file($script)) {
                $baseEvaluated['diagnostics']['top_candidates'] = array_slice(
                    $baseEvaluated['diagnostics']['top_candidates'] ?? [],
                    0,
                    $topLimit
                );

                return $baseEvaluated;
            }
        } catch (\Throwable) {
            $baseEvaluated['diagnostics']['top_candidates'] = array_slice(
                $baseEvaluated['diagnostics']['top_candidates'] ?? [],
                0,
                $topLimit
            );

            return $baseEvaluated;
        }

        $photosById = $candidatePhotos->keyBy('id');
        $topCandidatesInput = array_slice($baseEvaluated['diagnostics']['top_candidates'] ?? [], 0, 36);
        if ($topCandidatesInput === []) {
            return $baseEvaluated;
        }

        $payloadCandidates = [];
        foreach ($topCandidatesInput as $cand) {
            $photoId = (int) ($cand['photo_id'] ?? 0);
            /** @var OrderItemPhoto|null $photo */
            $photo = $photosById->get($photoId);
            if (! $photo) {
                continue;
            }
            $localPath = $resolveLocalPath($photo);
            $payloadCandidates[] = [
                'photo_id' => $photoId,
                'path' => is_string($localPath) ? $localPath : '',
                'embedding_score' => (float) ($cand['raw_embedding_score'] ?? $cand['embedding_score'] ?? 0.0),
                'hash_score' => (float) ($cand['hash_score'] ?? 0.0),
            ];
        }

        if ($payloadCandidates === []) {
            return $baseEvaluated;
        }

        $inputJson = json_encode([
            'query_path' => $queryPath,
            'rotate' => (int) ($artifact['rotate_deg'] ?? 0),
            'candidates' => $payloadCandidates,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (! is_string($inputJson)) {
            return $baseEvaluated;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open(
            sprintf('python3 %s rerank', escapeshellarg($script)),
            $descriptors,
            $pipes
        );

        if (! is_resource($process)) {
            return $baseEvaluated;
        }

        fwrite($pipes[0], $inputJson);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        if (! is_string($stdout) || trim($stdout) === '') {
            return $baseEvaluated;
        }

        $rerankedData = json_decode(trim($stdout), true);
        if (! is_array($rerankedData) || empty($rerankedData['ok']) || empty($rerankedData['results']) || ! is_array($rerankedData['results'])) {
            return $baseEvaluated;
        }

        $rerankedTop = [];
        foreach (array_slice($rerankedData['results'], 0, $topLimit) as $row) {
            $photoId = (int) ($row['photo_id'] ?? 0);
            /** @var OrderItemPhoto|null $photo */
            $photo = $photosById->get($photoId);
            if (! $photo) {
                continue;
            }
            $rerankedTop[] = [
                'photo_id' => $photoId,
                'code' => $photo->code ?? null,
                'confidence' => round((float) ($row['confidence'] ?? 0.0), 4),
                'hash_score' => isset($row['hash_score']) ? round((float) $row['hash_score'], 4) : null,
                'embedding_score' => isset($row['embedding_score']) ? round((float) $row['embedding_score'], 4) : null,
                'siglip_score' => isset($row['embedding_score']) ? round((float) $row['embedding_score'], 4) : null,
                'spatial_score' => isset($row['spatial_lab_score']) ? round((float) $row['spatial_lab_score'], 4) : null,
                'orb_score' => isset($row['orb_score']) ? round((float) $row['orb_score'], 4) : null,
                'match_method' => (string) ($row['match_method'] ?? 'visual_rerank'),
                'photo' => $photo,
            ];
        }

        if ($rerankedTop === []) {
            return $baseEvaluated;
        }

        $best = $rerankedTop[0];
        $runnerUp = $rerankedTop[1] ?? null;
        $bestConfidence = (float) $best['confidence'];
        $margin = $runnerUp ? $bestConfidence - (float) $runnerUp['confidence'] : 1.0;

        $topCandidatesClean = array_map(static function (array $item): array {
            $copy = $item;
            unset($copy['photo']);

            return $copy;
        }, $rerankedTop);

        $diagnostics = [
            ...$baseEvaluated['diagnostics'],
            'best_photo_id' => $best['photo_id'],
            'best_code' => $best['code'],
            'best_confidence' => round($bestConfidence, 4),
            'best_hash_score' => $best['hash_score'],
            'best_embedding_score' => $best['embedding_score'],
            'best_siglip_score' => $best['siglip_score'],
            'runner_up_photo_id' => $runnerUp['photo_id'] ?? null,
            'runner_up_confidence' => isset($runnerUp['confidence']) ? round((float) $runnerUp['confidence'], 4) : null,
            'top_candidates' => $topCandidatesClean,
            'query_orientation' => $rerankedData['query_orientation'] ?? ($artifact['query_orientation'] ?? null),
        ];

        $extra = [
            'normalized_preview_data_url' => $rerankedData['normalized_preview_data_url']
                ?? ($artifact['normalized_preview_data_url'] ?? null),
            'query_orientation' => $rerankedData['query_orientation']
                ?? ($artifact['query_orientation'] ?? null),
        ];

        if ($bestConfidence < $this->minConfidence) {
            return [
                ...$extra,
                'match' => null,
                'diagnostics' => [
                    ...$diagnostics,
                    'margin' => round($margin, 4),
                    'failure_reason' => 'confidence_below_threshold',
                ],
            ];
        }

        $needsManualReview = $bestConfidence < 0.80
            || $margin < $this->manualReviewMargin;

        return [
            ...$extra,
            'match' => [
                'photo' => $best['photo'],
                'confidence' => round($bestConfidence, 4),
                'needs_manual_review' => $needsManualReview,
                'match_method' => (string) $best['match_method'],
            ],
            'diagnostics' => [
                ...$diagnostics,
                'margin' => round($margin, 4),
                'needs_manual_review' => $needsManualReview,
                'failure_reason' => null,
            ],
        ];
    }

    public function buildGroupQrPayload(string $orderCode, OrderItem $item): string
    {
        return $orderCode.'-ITEM'.$item->id;
    }

    /**
     * URL đầy đủ của endpoint extract.
     *
     * Gom về một chỗ để dòng gọi thật và dòng log không bao giờ lệch nhau — trước đây
     * cả hai đều tự nối chuỗi `/extract`, nên khi dịch vụ FastAPI dời route sang
     * `/api/extract` (30/04/2026) log vẫn in URL trông có vẻ đúng.
     */
    private function extractUrl(): string
    {
        return $this->baseUrl.$this->extractPath;
    }

    /**
     * Diễn giải phần `detail` trong lỗi FastAPI thành chuỗi đọc được.
     *
     * FastAPI trả `detail` là chuỗi khi lỗi route (405/404) nhưng là MẢNG khi lỗi
     * validate (422), nên nối chuỗi thẳng sẽ vỡ "Array to string conversion".
     */
    private function describeExtractFailure(Response $response): string
    {
        $detail = $response->json('detail');

        if (is_string($detail) && trim($detail) !== '') {
            return $detail;
        }

        if ($detail !== null) {
            return (string) json_encode($detail, JSON_UNESCAPED_UNICODE);
        }

        return $response->body();
    }

    /**
     * @param  resource  $stream
     * @return array{qr_payloads: array<int, string>, image_fingerprint: ?string, image_embedding: array<int, float>, embedding_model: ?string, embedding_dimension: ?int, width: ?int, height: ?int, normalized_width: ?int, normalized_height: ?int, photo_detected: bool, normalization_mode: ?string, normalized_preview_data_url: ?string}
     */
    private function sendExtractRequest($stream, string $filename): array
    {
        try {
            $response = Http::timeout($this->timeout)
                ->attach('file', $stream, $filename)
                ->post($this->extractUrl());
        } catch (ConnectionException $exception) {
            Log::warning('[OrderRecognition] Recognition service unavailable', [
                'message' => $exception->getMessage(),
                'url' => $this->extractUrl(),
            ]);

            throw new RuntimeException('Recognition service is unavailable.');
        }

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Recognition service error: %s (HTTP %d tại %s)',
                $this->describeExtractFailure($response),
                $response->status(),
                $this->extractUrl(),
            ));
        }

        $payload = $response->json();
        $result = [
            'qr_payloads' => collect($payload['qr_payloads'] ?? [])
                ->filter(fn ($value) => is_string($value) && trim($value) !== '')
                ->map(fn ($value) => trim((string) $value))
                ->values()
                ->all(),
            'image_fingerprint' => isset($payload['image_fingerprint'])
                ? (string) $payload['image_fingerprint']
                : null,
            'image_embedding' => collect($payload['image_embedding'] ?? [])
                ->map(static fn ($value) => round((float) $value, 6))
                ->values()
                ->all(),
            'embedding_model' => isset($payload['embedding_model']) ? (string) $payload['embedding_model'] : null,
            'embedding_dimension' => isset($payload['embedding_dimension']) ? (int) $payload['embedding_dimension'] : null,
            'width' => isset($payload['width']) ? (int) $payload['width'] : null,
            'height' => isset($payload['height']) ? (int) $payload['height'] : null,
            'normalized_width' => isset($payload['normalized_width']) ? (int) $payload['normalized_width'] : null,
            'normalized_height' => isset($payload['normalized_height']) ? (int) $payload['normalized_height'] : null,
            'photo_detected' => (bool) ($payload['photo_detected'] ?? false),
            'normalization_mode' => isset($payload['normalization_mode'])
                ? (string) $payload['normalization_mode']
                : null,
            'normalized_preview_data_url' => isset($payload['normalized_preview_data_url'])
                ? (string) $payload['normalized_preview_data_url']
                : null,
        ];

        Log::info('[OrderRecognition] service.extract.response', [
            'filename' => $filename,
            'url' => $this->extractUrl(),
            'qr_payload_count' => count($result['qr_payloads']),
            'image_fingerprint' => $this->maskFingerprint($result['image_fingerprint']),
            'image_embedding_dimensions' => count($result['image_embedding']),
            'embedding_model' => $result['embedding_model'],
            'embedding_dimension' => $result['embedding_dimension'],
            'width' => $result['width'],
            'height' => $result['height'],
            'normalized_width' => $result['normalized_width'],
            'normalized_height' => $result['normalized_height'],
            'photo_detected' => $result['photo_detected'],
            'normalization_mode' => $result['normalization_mode'],
        ]);

        return $result;
    }

    private function maskFingerprint(?string $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return substr($value, 0, 8).'...';
    }

    private function calculateHashSimilarity(?string $queryHash, ?string $candidateHash): ?float
    {
        $queryHash = $this->normalizeFingerprint($queryHash);
        $candidateHash = $this->normalizeFingerprint($candidateHash);

        if ($queryHash === null || $candidateHash === null || strlen($queryHash) !== strlen($candidateHash)) {
            return null;
        }

        $left = hex2bin($queryHash);
        $right = hex2bin($candidateHash);

        if ($left === false || $right === false || strlen($left) !== strlen($right)) {
            return null;
        }

        $distance = 0;
        $maxBits = strlen($left) * 8;

        foreach (str_split($left) as $index => $char) {
            $xor = ord($char) ^ ord($right[$index]);
            $distance += $this->popcount($xor);
        }

        return max(0.0, 1.0 - ($distance / max($maxBits, 1)));
    }

    /**
     * @param  array<int, float|int>  $queryEmbedding
     * @param  array<int, float|int>  $candidateEmbedding
     */
    private function calculateRawEmbeddingSimilarity(array $queryEmbedding, array $candidateEmbedding): ?float
    {
        if ($queryEmbedding === [] || $candidateEmbedding === [] || count($queryEmbedding) !== count($candidateEmbedding)) {
            return null;
        }

        $dot = 0.0;
        $leftNorm = 0.0;
        $rightNorm = 0.0;

        foreach ($queryEmbedding as $index => $value) {
            $left = (float) $value;
            $right = (float) $candidateEmbedding[$index];
            $dot += $left * $right;
            $leftNorm += $left * $left;
            $rightNorm += $right * $right;
        }

        if ($leftNorm <= 0.0 || $rightNorm <= 0.0) {
            return null;
        }

        $cosine = $dot / (sqrt($leftNorm) * sqrt($rightNorm));

        return max(0.0, min(1.0, ($cosine + 1.0) / 2.0));
    }

    /**
     * Hiệu chuẩn lại điểm SigLIP 768 chiều để tránh hiện tượng hai ảnh cưới khác hẳn nhau
     * vẫn đạt cosine ~0.70 -> raw score ~85% vượt ngưỡng min_confidence (70%).
     */
    private function calibrateEmbeddingScore(?float $rawScore, int $dimension): ?float
    {
        if ($rawScore === null) {
            return null;
        }

        if ($dimension < 64) {
            return $rawScore;
        }

        $cosine = ($rawScore * 2.0) - 1.0;

        if ($cosine <= 0.50) {
            return max(0.0, ($cosine + 1.0) / 4.5);
        }

        if ($cosine <= 0.73) {
            return 0.3333 + (($cosine - 0.50) / 0.23) * 0.3467;
        }

        return min(1.0, 0.6800 + (($cosine - 0.73) / 0.27) * 0.3200);
    }

    private function normalizeFingerprint(?string $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = strtolower(trim($value));

        if ($value === '' || ! ctype_xdigit($value)) {
            return null;
        }

        return $value;
    }

    private function popcount(int $value): int
    {
        if (self::$popcountTable === null) {
            self::$popcountTable = [];
            for ($index = 0; $index < 256; $index++) {
                self::$popcountTable[$index] = substr_count(decbin($index), '1');
            }
        }

        return self::$popcountTable[$value] ?? 0;
    }
}
