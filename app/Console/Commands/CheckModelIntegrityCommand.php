<?php

namespace App\Console\Commands;

use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Console\Command;
use ReflectionClass;

class CheckModelIntegrityCommand extends Command
{
    protected $signature = 'workshop:check-models';

    protected $description = 'Kiem tra tinh toan ven cua cac Model quan trong (User, OrderItem) cho he thong';

    public function handle(): int
    {
        $this->info('=== KIEM TRA TINH TOAN VEN CUA MODEL ===');
        $hasError = false;

        // 1. Kiem tra User Model
        $this->line("\n[1] Kiem tra App\\Models\\User:");
        $userMethods = [
            'getProductionDepartments' => 'Phan khau san xuat (go, khung_t, album)',
            'canConfirmDepartment' => 'Kiem tra quyen xac nhan khau san xuat',
            'getProductionDepartment' => 'Lay khau san xuat chinh cua user',
            'isShipper' => 'Nhan dien role Shipper (khong phan biet hoa thuong)',
            'isDeliveryStaff' => 'Nhan dien nhan vien giao hang / quay',
            'isIn' => 'Nhan dien nhan vien in an',
            'isKhungT' => 'Nhan dien thợ Khung T',
            'isAlbum' => 'Nhan dien thợ Album',
            'isProduction' => 'Nhan dien thợ Gỗ / San xuat',
            'isProductionDepartment' => 'Kiem tra user co thuoc bat ky khau san xuat nao',
            'isAccountant' => 'Nhan dien ke toan',
            'canAccessAccountantDashboard' => 'Quyen truy cap dashboard ke toan',
        ];

        $userRef = new ReflectionClass(User::class);
        foreach ($userMethods as $m => $desc) {
            if ($userRef->hasMethod($m)) {
                $this->line("  [PASS] Method {$m}() - {$desc}");
            } else {
                $this->error("  [FAIL] THIEU METHOD BAT BUOC: {$m}() - {$desc}");
                $hasError = true;
            }
        }

        // Test method behavior on User
        $dualUsername = ((array) config('brand.go_and_khung_t_usernames'))[0] ?? null;
        if ($dualUsername === null) {
            $this->line('  [SKIP] GO_KHUNG_T_USERNAMES is empty');
        } else {
            $depts = (new User(['username' => $dualUsername]))->getProductionDepartments();
            if (in_array('go', $depts, true) && in_array('khung_t', $depts, true)) {
                $this->line("  [PASS] {$dualUsername} correctly assigned both 'go' and 'khung_t'");
            } else {
                $this->error("  [FAIL] {$dualUsername} must have both 'go' and 'khung_t' in getProductionDepartments()");
                $hasError = true;
            }
        }

        // 2. Kiem tra OrderItem Model
        $this->line("\n[2] Kiem tra App\\Models\\OrderItem:");
        $itemConstants = [
            'STATUS_CREATED' => 'created',
            'STATUS_PRINTING' => 'printing',
            'STATUS_PRINTED' => 'printed',
            'STATUS_IN_PRODUCTION' => 'in_production',
            'STATUS_PRODUCED' => 'produced',
        ];

        $itemRef = new ReflectionClass(OrderItem::class);
        foreach ($itemConstants as $c => $val) {
            if ($itemRef->hasConstant($c) && $itemRef->getConstant($c) === $val) {
                $this->line("  [PASS] Constant {$c} = '{$val}'");
            } else {
                $this->error("  [FAIL] THIEU HOAC SAI CONSTANT: {$c}");
                $hasError = true;
            }
        }

        $itemMethods = [
            'getDepartment' => 'Xac dinh khau san xuat (go / khung_t / album)',
            'getDepartmentName' => 'Ten khau tieng Viet hien thi tem & slip',
            'isAlbumItem' => 'Nhan dien san pham Album',
            'isKhungTItem' => 'Nhan dien san pham Khung T',
        ];

        foreach ($itemMethods as $m => $desc) {
            if ($itemRef->hasMethod($m)) {
                $this->line("  [PASS] Method {$m}() - {$desc}");
            } else {
                $this->error("  [FAIL] THIEU METHOD BAT BUOC: {$m}() - {$desc}");
                $hasError = true;
            }
        }

        if ($hasError) {
            $this->error("\n=> PHAT HIEN LOI TOAN VEN MODEL! Vui long khong ghi de hoac xoa cac method/constant tren.");

            return 1;
        }

        $this->info("\n=> TAT CA MODEL DANG TRONG TRANG THAI TOAN VEN VA SAN SANG HOAT DONG.");

        return 0;
    }
}
