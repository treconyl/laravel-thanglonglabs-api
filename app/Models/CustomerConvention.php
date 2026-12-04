<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Quy ??c nh?n di?n s?n ph?m & c?u h?nh ch?n ?? ri?ng cho t?ng kh?ch h?ng.
 *
 * - recognition_mode:
 *     'folder_only'      -> Ch? nh?n di?n t?n th? m?c (m?c ??nh)
 *     'file_only'        -> Ch? nh?n di?n t?n file (khi t?t c? file n?m chung 1 m?c)
 *     'folder_and_file'  -> K?t h?p (?u ti?n th? m?c, n?u ?nh n?m ph?ng ? g?c th? nh?n di?n t?n file)
 *
 * - frame_stand_mode:
 *     'auto'             -> Theo t?n g?i kh?ch ??t (c? ch? "+ ch?n" th? c? ch?n)
 *     'always_stand'     -> Lu?n c? ch?n (t?nh ph? 20K theo gi? web, c?ng v?o h?a ??n, phi?u SX hi?n c? ch?n; b? qua cho ?nh 4K to)
 *     'never_stand'      -> Lu?n kh?ng c? ch?n
 *
 * - product_aliases:
 *     array<array{alias: string, product_id: int, note?: string}>
 *
 * - suffix_mappings:
 *     array<array{customer_suffix: string, web_suffix: string}>
 */
class CustomerConvention extends Model
{
    use HasFactory;

    public const RECOGNITION_FOLDER_ONLY = 'folder_only';

    public const RECOGNITION_FILE_ONLY = 'file_only';

    public const RECOGNITION_FOLDER_AND_FILE = 'folder_and_file';

    public const STAND_AUTO = 'auto';

    public const STAND_ALWAYS = 'always_stand';

    public const STAND_ALWAYS_FREE = 'always_stand_free';

    public const STAND_NEVER = 'never_stand';

    protected $fillable = [
        'user_id',
        'recognition_mode',
        'frame_stand_mode',
        'auto_border_8k',
        'print_lab_machine',
        'auto_crop_lab_nk',
        'large_photo_box_4k',
        'large_photo_box_4km',
        'product_aliases',
        'suffix_mappings',
        'folder_naming_profile',
    ];

    /** Admin folder-parsing profiles (`folder_naming_profile`); null = standard parsing. */
    public const FOLDER_NAMING_PROFILES = ['t_frame_sets', 'enlargement_60x90'];

    protected $casts = [
        'auto_border_8k' => 'boolean',
        'print_lab_machine' => 'boolean',
        'auto_crop_lab_nk' => 'boolean',
        'large_photo_box_4k' => 'boolean',
        'large_photo_box_4km' => 'boolean',
        'product_aliases' => 'array',
        'suffix_mappings' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
