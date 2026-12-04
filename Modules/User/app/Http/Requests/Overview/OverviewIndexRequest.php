<?php

namespace Modules\User\Http\Requests\Overview;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OverviewIndexRequest extends FormRequest
{
    /**
     * Khoảng thời gian mặc định khi client không truyền `range`.
     */
    public const DEFAULT_RANGE = '30d';

    /**
     * Các khoảng thời gian được phép cho biểu đồ trang Tổng quan.
     *
     * @var array<int, string>
     */
    public const ALLOWED_RANGES = ['7d', '30d', '12m'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'range' => ['sometimes', 'string', Rule::in(self::ALLOWED_RANGES)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'range.string' => 'Khoảng thời gian không hợp lệ.',
            'range.in' => 'Khoảng thời gian không hợp lệ. Chỉ chấp nhận: '.implode(', ', self::ALLOWED_RANGES).'.',
        ];
    }

    /**
     * Khoá khoảng thời gian đã qua kiểm tra, mặc định `30d`.
     */
    public function rangeKey(): string
    {
        return (string) ($this->validated()['range'] ?? self::DEFAULT_RANGE);
    }
}
