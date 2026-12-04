<?php

namespace App\Services\Order;

use App\Models\Order;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class PriorityCustomerService
{
    /**
     * Giờ chốt đơn khách ưu tiên (trước 17:00:00 giờ Việt Nam, tức 00:00:00 -> 16:59:59).
     */
    public const CUTOFF_HOUR = 17;

    public const CACHE_KEY = 'priority_customers_active_data_v1';

    /**
     * Bộ nhớ đệm trong vòng đời 1 request để tránh query lặp khi render danh sách đơn hàng.
     *
     * @var array{user_ids: array<int, int>, keywords: array<int, string>, cutoff_hour: int}|null
     */
    private static ?array $memoizedData = null;

    /**
     * Chuẩn hoá chuỗi: bỏ dấu tiếng Việt, chữ thường, bỏ ký tự đặc biệt.
     */
    public static function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $trans = [
            'à' => 'a', 'á' => 'a', 'ả' => 'a', 'ã' => 'a', 'ạ' => 'a', 'ă' => 'a', 'ằ' => 'a', 'ắ' => 'a', 'ẳ' => 'a', 'ẵ' => 'a', 'ặ' => 'a', 'â' => 'a', 'ầ' => 'a', 'ấ' => 'a', 'ẩ' => 'a', 'ẫ' => 'a', 'ậ' => 'a',
            'è' => 'e', 'é' => 'e', 'ẻ' => 'e', 'ẽ' => 'e', 'ẹ' => 'e', 'ê' => 'e', 'ề' => 'e', 'ế' => 'e', 'ể' => 'e', 'ễ' => 'e', 'ệ' => 'e',
            'ì' => 'i', 'í' => 'i', 'ỉ' => 'i', 'ĩ' => 'i', 'ị' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ỏ' => 'o', 'õ' => 'o', 'ọ' => 'o', 'ô' => 'o', 'ồ' => 'o', 'ố' => 'o', 'ổ' => 'o', 'ỗ' => 'o', 'ộ' => 'o', 'ơ' => 'o', 'ờ' => 'o', 'ớ' => 'o', 'ở' => 'o', 'ỡ' => 'o', 'ợ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'ủ' => 'u', 'ũ' => 'u', 'ụ' => 'u', 'ư' => 'u', 'ừ' => 'u', 'ứ' => 'u', 'ử' => 'u', 'ữ' => 'u', 'ự' => 'u',
            'ỳ' => 'y', 'ý' => 'y', 'ỷ' => 'y', 'ỹ' => 'y', 'ỵ' => 'y',
            'đ' => 'd',
        ];
        $text = strtr($text, $trans);

        return preg_replace('/[^a-z0-9]/', '', $text) ?? '';
    }

    /**
     * Lấy danh sách user_ids và keywords của khách hàng đang được gán ưu tiên từ DB (có cache).
     *
     * @return array{user_ids: array<int, int>, keywords: array<int, string>, always_user_ids: array<int, int>, always_keywords: array<int, string>, cutoff_hour: int}
     */
    public static function getActivePriorityData(): array
    {
        if (self::$memoizedData !== null) {
            return self::$memoizedData;
        }

        try {
            self::$memoizedData = Cache::remember(self::CACHE_KEY, 600, function () {
                return self::buildActivePriorityDataFromDb();
            });

            return self::$memoizedData;
        } catch (Throwable) {
            // Cache/DB down: nobody is priority rather than a stale hard-coded list.
            return [
                'user_ids' => [],
                'keywords' => [],
                'always_user_ids' => [],
                'always_keywords' => [],
                'cutoff_hour' => self::CUTOFF_HOUR,
            ];
        }
    }

    /**
     * Xây dựng danh sách khách hàng ưu tiên trực tiếp từ bảng `users`.
     *
     * @return array{user_ids: array<int, int>, keywords: array<int, string>, always_user_ids: array<int, int>, always_keywords: array<int, string>, cutoff_hour: int}
     */
    public static function buildActivePriorityDataFromDb(): array
    {
        $hasPriorityCol = Schema::hasColumn('users', 'is_priority_customer');
        $hasAfterCutoffCol = Schema::hasColumn('users', 'is_priority_after_cutoff');

        $directIds = ! $hasPriorityCol ? [] : User::query()
            ->where('is_staff', User::IS_USER)
            ->where(function ($q) use ($hasAfterCutoffCol) {
                $q->where('is_priority_customer', true);
                if ($hasAfterCutoffCol) {
                    $q->orWhere('is_priority_after_cutoff', true);
                }
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $alwaysDirectIds = $hasAfterCutoffCol
            ? User::query()
                ->where('is_staff', User::IS_USER)
                ->where('is_priority_after_cutoff', true)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        if ($directIds === []) {
            return [
                'user_ids' => [],
                'keywords' => [],
                'always_user_ids' => [],
                'always_keywords' => [],
                'cutoff_hour' => self::CUTOFF_HOUR,
            ];
        }

        $alwaysDirectMap = array_fill_keys($alwaysDirectIds, true);

        $users = User::query()
            ->where('is_staff', User::IS_USER)
            ->where(function ($q) use ($directIds) {
                $q->whereIn('id', $directIds)
                    ->orWhereIn('parent_user_id', $directIds);
            })
            ->get(['id', 'parent_user_id', 'name', 'shop_name', 'customer_code']);

        $userIds = [];
        $keywordsMap = [];
        $alwaysUserIds = [];
        $alwaysKeywordsMap = [];

        foreach ($users as $u) {
            $uid = (int) $u->id;
            $ownerId = $u->parent_user_id ? (int) $u->parent_user_id : $uid;
            $userIds[$uid] = $uid;
            $isAlways = isset($alwaysDirectMap[$uid]) || isset($alwaysDirectMap[$ownerId]);
            if ($isAlways) {
                $alwaysUserIds[$uid] = $uid;
            }

            foreach ([$u->shop_name, $u->name] as $rawName) {
                $raw = trim((string) $rawName);
                if ($raw === '') {
                    continue;
                }

                $fullNorm = self::normalize($raw);
                if (strlen($fullNorm) >= 3) {
                    $keywordsMap[$fullNorm] = true;
                    if ($isAlways) {
                        $alwaysKeywordsMap[$fullNorm] = true;
                    }
                }

                $withoutParens = preg_replace('/\s*\([^)]*\)/u', '', $raw) ?? $raw;
                $cleanNorm = self::normalize($withoutParens);
                $cleanNorm = preg_replace('/(ohd|hdkogia|kle)$/', '', $cleanNorm) ?? $cleanNorm;
                if (strlen($cleanNorm) >= 3) {
                    $keywordsMap[$cleanNorm] = true;
                    if ($isAlways) {
                        $alwaysKeywordsMap[$cleanNorm] = true;
                    }
                }
            }
        }

        $keywords = array_keys($keywordsMap);
        usort($keywords, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        $alwaysKeywords = array_keys($alwaysKeywordsMap);
        usort($alwaysKeywords, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return [
            'user_ids' => array_values($userIds),
            'keywords' => array_values($keywords),
            'always_user_ids' => array_values($alwaysUserIds),
            'always_keywords' => array_values($alwaysKeywords),
            'cutoff_hour' => self::CUTOFF_HOUR,
        ];
    }

    /**
     * Xoá cache danh sách khách ưu tiên và đẩy đồng bộ sang máy chủ AI (port 8005).
     */
    public static function clearCacheAndSyncAi(): array
    {
        self::$memoizedData = null;
        Cache::forget(self::CACHE_KEY);

        $data = self::getActivePriorityData();

        $baseUrl = rtrim((string) config('services.workshop.url', ''), '/');
        if ($baseUrl !== '') {
            try {
                Http::timeout(5)->post("{$baseUrl}/api/priority-customers", [
                    'user_ids' => $data['user_ids'],
                    'keywords' => $data['keywords'],
                    'always_user_ids' => $data['always_user_ids'] ?? [],
                    'always_keywords' => $data['always_keywords'] ?? [],
                    'cutoff_hour' => self::CUTOFF_HOUR,
                    'updated_at' => now()->toIso8601String(),
                ]);
            } catch (Throwable $e) {
                Log::warning('[PriorityCustomerService] Không thể đồng bộ danh sách ưu tiên sang AI Server', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $data;
    }

    /**
     * Kiểm tra một khách hàng có thuộc danh sách khách ưu tiên hay không.
     */
    public static function isPriorityCustomer(User|int|string|null $userOrShop, ?User $loadedUser = null): bool
    {
        if ($userOrShop === null) {
            return false;
        }

        $data = self::getActivePriorityData();
        $activeIds = $data['user_ids'];
        $activeKeywords = $data['keywords'];

        if (is_numeric($userOrShop)) {
            $userId = (int) $userOrShop;
            if (in_array($userId, $activeIds, true)) {
                return true;
            }
            $user = self::hasFlag($loadedUser, $userId, 'is_priority_customer')
                ? $loadedUser
                : User::select(['id', 'parent_user_id', 'is_priority_customer'])->find($userId);
            if (! $user) {
                return false;
            }
            if ($user->is_priority_customer) {
                return true;
            }
            if ($user->parent_user_id && in_array((int) $user->parent_user_id, $activeIds, true)) {
                return true;
            }

            return false;
        }

        if ($userOrShop instanceof User) {
            if ($userOrShop->is_priority_customer || in_array((int) $userOrShop->id, $activeIds, true)) {
                return true;
            }
            if ($userOrShop->parent_user_id && in_array((int) $userOrShop->parent_user_id, $activeIds, true)) {
                return true;
            }

            return $userOrShop->effectivePriorityCustomer();
        }

        if (is_string($userOrShop)) {
            $normalized = self::normalize($userOrShop);
            if ($normalized === '') {
                return false;
            }
            foreach ($activeKeywords as $kw) {
                if ($kw !== '' && str_contains($normalized, $kw)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Kiểm tra thời điểm đặt hàng có trước 17:00:00 (giờ VN) hay không.
     */
    public static function isOrderBefore17h(Order|Carbon|string|null $orderOrTime): bool
    {
        if ($orderOrTime === null) {
            return false;
        }

        if ($orderOrTime instanceof Order) {
            $time = $orderOrTime->created_at;
        } elseif (is_string($orderOrTime)) {
            $time = Carbon::parse($orderOrTime);
        } else {
            $time = $orderOrTime;
        }

        if (! $time) {
            return false;
        }

        $vnTime = $time->copy()->setTimezone('Asia/Ho_Chi_Minh');

        return (int) $vnTime->format('H') < self::CUTOFF_HOUR;
    }

    /**
     * Xác định dấu ưu tiên cho đơn hàng:
     * - 'yellow': Đơn nhân viên tự tích ưu tiên (hiển thị ô vuông vàng trên ảnh, ngọn lửa vàng trên web).
     * - 'red': Đơn khách tự tích gấp (hiển thị ô vuông đỏ trên ảnh, ngọn lửa đỏ trên web).
     * - 'green': Khách thuộc danh sách ưu tiên gửi đơn trước 17h (hiển thị ô vuông xanh lá trên ảnh).
     * - null: Đơn thường không có dấu ưu tiên.
     */
    /**
     * Kiểm tra một khách hàng có thuộc danh sách khách ưu tiên cả sau 17h hay không.
     */
    public static function isPriorityAfterCutoffCustomer(User|int|string|null $userOrShop, ?User $loadedUser = null): bool
    {
        if ($userOrShop === null) {
            return false;
        }

        $data = self::getActivePriorityData();
        $alwaysIds = $data['always_user_ids'] ?? [];
        $alwaysKeywords = $data['always_keywords'] ?? [];

        if (is_numeric($userOrShop)) {
            $userId = (int) $userOrShop;
            if (in_array($userId, $alwaysIds, true)) {
                return true;
            }
            $user = self::hasFlag($loadedUser, $userId, 'is_priority_after_cutoff')
                ? $loadedUser
                : User::select(['id', 'parent_user_id', 'is_priority_after_cutoff'])->find($userId);
            if (! $user) {
                return false;
            }
            if ($user->is_priority_after_cutoff) {
                return true;
            }
            if ($user->parent_user_id && in_array((int) $user->parent_user_id, $alwaysIds, true)) {
                return true;
            }

            return $user->effectivePriorityAfterCutoffCustomer();
        }

        if ($userOrShop instanceof User) {
            if ($userOrShop->is_priority_after_cutoff || in_array((int) $userOrShop->id, $alwaysIds, true)) {
                return true;
            }
            if ($userOrShop->parent_user_id && in_array((int) $userOrShop->parent_user_id, $alwaysIds, true)) {
                return true;
            }

            return $userOrShop->effectivePriorityAfterCutoffCustomer();
        }

        if (is_string($userOrShop)) {
            $normalized = self::normalize($userOrShop);
            if ($normalized === '') {
                return false;
            }
            foreach ($alwaysKeywords as $kw) {
                if ($kw !== '' && str_contains($normalized, $kw)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The eager-loaded user can stand in for a `find()` only when it carries the id, parent key and the flag. */
    private static function hasFlag(?User $user, int $userId, string $flag): bool
    {
        if ($user === null || (int) $user->id !== $userId) {
            return false;
        }
        $attributes = $user->getAttributes();

        return array_key_exists($flag, $attributes) && array_key_exists('parent_user_id', $attributes);
    }

    public static function resolvePriorityMark(Order $order): ?string
    {
        if ($order->isStaffRush()) {
            return 'yellow';
        }

        if ($order->rush) {
            return 'red';
        }

        // List endpoints eager-load `user` with the flag columns: reuse it instead of one `users` query per order.
        $loaded = $order->relationLoaded('user') && $order->user instanceof User ? $order->user : null;

        $isAlwaysPriority = $order->user_id
            ? self::isPriorityAfterCutoffCustomer((int) $order->user_id, $loaded)
            : self::isPriorityAfterCutoffCustomer($order->shop_name ?? $order->delivery_name ?? $order->customer_name);

        if ($isAlwaysPriority) {
            return 'green';
        }

        $isPriority = $order->user_id
            ? self::isPriorityCustomer((int) $order->user_id, $loaded)
            : self::isPriorityCustomer($order->shop_name ?? $order->delivery_name ?? $order->customer_name);

        if ($isPriority && self::isOrderBefore17h($order)) {
            return 'green';
        }

        return null;
    }
}
