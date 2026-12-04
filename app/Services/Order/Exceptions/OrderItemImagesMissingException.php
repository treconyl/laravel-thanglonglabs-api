<?php

namespace App\Services\Order\Exceptions;

use RuntimeException;

/**
 * Có ít nhất một sản phẩm chưa tải đủ số ảnh tối thiểu → KHÔNG tạo đơn.
 *
 * Service tạo đơn không được tự trả HTTP response (sai tầng), nên nó ném lỗi này
 * kèm danh sách lỗi theo từng dòng sản phẩm. Controller là nơi render 422.
 *
 * ⚠️ Giữ nguyên `itemErrors()` (kể cả KHOÁ của mảng = vị trí sản phẩm trong đơn):
 * form tạo đơn của khách parse đúng shape `errors.items[{item_index, product_id,
 * required_quantity, uploaded_quantity, missing_quantity, message}]` để tô đỏ đúng
 * ô sản phẩm còn thiếu ảnh (xem `mapApiItemValidationErrors` bên Next.js).
 */
class OrderItemImagesMissingException extends RuntimeException
{
    /**
     * Thông điệp mặc định — dùng chung cho MỌI đường tạo đơn để khách và admin
     * đọc cùng một câu, không lệch chữ giữa hai form.
     */
    public const DEFAULT_MESSAGE = 'Vui lòng tải đủ số ảnh tối thiểu cho từng sản phẩm trước khi tạo đơn.';

    /**
     * Ảnh đã upload nhưng file không còn trên máy chủ lúc bấm tạo đơn — khác hẳn
     * "chưa tải đủ ảnh", nên câu chữ phải khác để khách biết là tải LẠI, không
     * phải tải THÊM.
     */
    public const FILES_GONE_MESSAGE = 'Một số ảnh không còn trên máy chủ. Vui lòng tải lại những ảnh đó rồi tạo đơn.';

    /**
     * @param  array<int, array{item_index: int, product_id: int, required_quantity: int, uploaded_quantity: int, missing_quantity: int, message: string}>  $itemErrors
     */
    public function __construct(
        private readonly array $itemErrors,
        string $message = self::DEFAULT_MESSAGE
    ) {
        parent::__construct($message);
    }

    /**
     * @return array<int, array{item_index: int, product_id: int, required_quantity: int, uploaded_quantity: int, missing_quantity: int, message: string}>
     */
    public function itemErrors(): array
    {
        return $this->itemErrors;
    }
}
