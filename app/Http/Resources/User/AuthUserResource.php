<?php

namespace App\Http\Resources\User;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * The signed-in account returned by the login endpoints (admin, customer, Google One Tap).
 *
 * Whitelist over the model's own serialization, so the shape the apps already read stays the same
 * while verification codes, password hashes and tokens can never slip in.
 */
class AuthUserResource extends JsonResource
{
    /** @var list<string> */
    private const FIELDS = [
        'id', 'parent_user_id', 'name', 'shop_name', 'tax_code', 'customer_code', 'username', 'email',
        'email_verified_at', 'description', 'phone', 'affiliate_code', 'referred_by_id', 'image', 'status',
        'gender', 'is_staff', 'is_walk_in', 'wallet_id', 'allow_debt', 'debt_limit', 'rush_limit',
        'payout_method', 'payout_bank_code', 'payout_bank_name', 'payout_account_name', 'payout_account_number',
        'payout_usdt_address', 'payout_usdt_network', 'payout_configured_at', 'heard_from', 'price_adjustment',
        'payment_before_production', 'is_priority_customer', 'is_priority_after_cutoff',
        'is_familiar_carrier_customer', 'created_at', 'updated_at',
        // Appended attributes and relations the controllers load.
        'account_type', 'can_view_finance', 'role', 'wallet', 'roles',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return Arr::only($this->resource->toArray(), self::FIELDS);
    }
}
