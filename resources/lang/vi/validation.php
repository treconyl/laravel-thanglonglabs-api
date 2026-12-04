<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | Bản dịch tiếng Việt cho thông báo lỗi mặc định của validator.
    |
    | APP_LOCALE và APP_FALLBACK_LOCALE đều là "vi", nên nếu thiếu khoá ở đây
    | Laravel sẽ trả về key thô (ví dụ "validation.max.string") cho frontend.
    | Giữ file này đủ khoá so với lang/en/validation.php mỗi khi nâng Laravel.
    |
    */

    'accepted' => 'Bạn phải chấp nhận :attribute.',
    'accepted_if' => 'Bạn phải chấp nhận :attribute khi :other là :value.',
    'active_url' => ':attribute không phải là một URL hợp lệ.',
    'after' => ':attribute phải là ngày sau :date.',
    'after_or_equal' => ':attribute phải là ngày sau hoặc bằng :date.',
    'alpha' => ':attribute chỉ được chứa chữ cái.',
    'alpha_dash' => ':attribute chỉ được chứa chữ cái, số, dấu gạch ngang và gạch dưới.',
    'alpha_num' => ':attribute chỉ được chứa chữ cái và số.',
    'any_of' => ':attribute không hợp lệ.',
    'array' => ':attribute phải là một mảng.',
    'ascii' => ':attribute chỉ được chứa ký tự và ký hiệu một byte.',
    'before' => ':attribute phải là ngày trước :date.',
    'before_or_equal' => ':attribute phải là ngày trước hoặc bằng :date.',
    'between' => [
        'array' => ':attribute phải có từ :min đến :max phần tử.',
        'file' => ':attribute phải có dung lượng từ :min đến :max KB.',
        'numeric' => ':attribute phải nằm trong khoảng :min đến :max.',
        'string' => ':attribute phải có độ dài từ :min đến :max ký tự.',
    ],
    'boolean' => ':attribute phải là đúng hoặc sai.',
    'can' => ':attribute chứa giá trị không được phép.',
    'confirmed' => ':attribute nhập lại không khớp.',
    'contains' => ':attribute còn thiếu một giá trị bắt buộc.',
    'current_password' => 'Mật khẩu không chính xác.',
    'date' => ':attribute không phải là ngày hợp lệ.',
    'date_equals' => ':attribute phải là ngày bằng :date.',
    'date_format' => ':attribute không đúng định dạng :format.',
    'decimal' => ':attribute phải có :decimal chữ số thập phân.',
    'declined' => ':attribute phải được từ chối.',
    'declined_if' => ':attribute phải được từ chối khi :other là :value.',
    'different' => ':attribute và :other phải khác nhau.',
    'digits' => ':attribute phải gồm :digits chữ số.',
    'digits_between' => ':attribute phải gồm từ :min đến :max chữ số.',
    'dimensions' => ':attribute có kích thước ảnh không hợp lệ.',
    'distinct' => ':attribute bị trùng giá trị.',
    'doesnt_contain' => ':attribute không được chứa bất kỳ giá trị nào sau: :values.',
    'doesnt_end_with' => ':attribute không được kết thúc bằng một trong: :values.',
    'doesnt_start_with' => ':attribute không được bắt đầu bằng một trong: :values.',
    'email' => ':attribute không phải là địa chỉ email hợp lệ.',
    'encoding' => ':attribute phải được mã hoá dạng :encoding.',
    'ends_with' => ':attribute phải kết thúc bằng một trong: :values.',
    'enum' => ':attribute được chọn không hợp lệ.',
    'exists' => ':attribute được chọn không tồn tại.',
    'extensions' => ':attribute phải có phần mở rộng là một trong: :values.',
    'file' => ':attribute phải là một tệp.',
    'filled' => ':attribute không được để trống.',
    'gt' => [
        'array' => ':attribute phải có nhiều hơn :value phần tử.',
        'file' => ':attribute phải lớn hơn :value KB.',
        'numeric' => ':attribute phải lớn hơn :value.',
        'string' => ':attribute phải dài hơn :value ký tự.',
    ],
    'gte' => [
        'array' => ':attribute phải có ít nhất :value phần tử.',
        'file' => ':attribute phải lớn hơn hoặc bằng :value KB.',
        'numeric' => ':attribute phải lớn hơn hoặc bằng :value.',
        'string' => ':attribute phải dài ít nhất :value ký tự.',
    ],
    'hex_color' => ':attribute phải là mã màu hex hợp lệ.',
    'image' => ':attribute phải là một hình ảnh.',
    'in' => ':attribute được chọn không hợp lệ.',
    'in_array' => ':attribute phải tồn tại trong :other.',
    'in_array_keys' => ':attribute phải chứa ít nhất một trong các khoá: :values.',
    'integer' => ':attribute phải là số nguyên.',
    'ip' => ':attribute phải là địa chỉ IP hợp lệ.',
    'ipv4' => ':attribute phải là địa chỉ IPv4 hợp lệ.',
    'ipv6' => ':attribute phải là địa chỉ IPv6 hợp lệ.',
    'json' => ':attribute phải là chuỗi JSON hợp lệ.',
    'list' => ':attribute phải là một danh sách.',
    'lowercase' => ':attribute phải viết thường.',
    'lt' => [
        'array' => ':attribute phải có ít hơn :value phần tử.',
        'file' => ':attribute phải nhỏ hơn :value KB.',
        'numeric' => ':attribute phải nhỏ hơn :value.',
        'string' => ':attribute phải ngắn hơn :value ký tự.',
    ],
    'lte' => [
        'array' => ':attribute không được có quá :value phần tử.',
        'file' => ':attribute phải nhỏ hơn hoặc bằng :value KB.',
        'numeric' => ':attribute phải nhỏ hơn hoặc bằng :value.',
        'string' => ':attribute không được dài quá :value ký tự.',
    ],
    'mac_address' => ':attribute phải là địa chỉ MAC hợp lệ.',
    'max' => [
        'array' => ':attribute không được có quá :max phần tử.',
        'file' => ':attribute không được lớn hơn :max KB.',
        'numeric' => ':attribute không được lớn hơn :max.',
        'string' => ':attribute không được dài quá :max ký tự.',
    ],
    'max_digits' => ':attribute không được có quá :max chữ số.',
    'mimes' => ':attribute phải là tệp có định dạng: :values.',
    'mimetypes' => ':attribute phải là tệp có định dạng: :values.',
    'min' => [
        'array' => ':attribute phải có ít nhất :min phần tử.',
        'file' => ':attribute phải có dung lượng ít nhất :min KB.',
        'numeric' => ':attribute phải lớn hơn hoặc bằng :min.',
        'string' => ':attribute phải có ít nhất :min ký tự.',
    ],
    'min_digits' => ':attribute phải có ít nhất :min chữ số.',
    'missing' => ':attribute không được xuất hiện.',
    'missing_if' => ':attribute không được xuất hiện khi :other là :value.',
    'missing_unless' => ':attribute không được xuất hiện trừ khi :other là :value.',
    'missing_with' => ':attribute không được xuất hiện khi có :values.',
    'missing_with_all' => ':attribute không được xuất hiện khi có đủ :values.',
    'multiple_of' => ':attribute phải là bội số của :value.',
    'not_in' => ':attribute được chọn không hợp lệ.',
    'not_regex' => ':attribute có định dạng không hợp lệ.',
    'numeric' => ':attribute phải là một số.',
    'password' => [
        'letters' => ':attribute phải chứa ít nhất một chữ cái.',
        'mixed' => ':attribute phải chứa ít nhất một chữ hoa và một chữ thường.',
        'numbers' => ':attribute phải chứa ít nhất một chữ số.',
        'symbols' => ':attribute phải chứa ít nhất một ký tự đặc biệt.',
        'uncompromised' => ':attribute đã từng bị lộ trong một vụ rò rỉ dữ liệu. Vui lòng chọn giá trị khác.',
    ],
    'present' => ':attribute phải được gửi lên.',
    'present_if' => ':attribute phải được gửi lên khi :other là :value.',
    'present_unless' => ':attribute phải được gửi lên trừ khi :other là :value.',
    'present_with' => ':attribute phải được gửi lên khi có :values.',
    'present_with_all' => ':attribute phải được gửi lên khi có đủ :values.',
    'prohibited' => ':attribute không được phép.',
    'prohibited_if' => ':attribute không được phép khi :other là :value.',
    'prohibited_if_accepted' => ':attribute không được phép khi :other được chấp nhận.',
    'prohibited_if_declined' => ':attribute không được phép khi :other bị từ chối.',
    'prohibited_unless' => ':attribute không được phép trừ khi :other nằm trong :values.',
    'prohibits' => ':attribute khiến :other không được phép xuất hiện.',
    'regex' => ':attribute có định dạng không hợp lệ.',
    'required' => 'Vui lòng nhập :attribute.',
    'required_array_keys' => ':attribute phải chứa các khoá: :values.',
    'required_if' => 'Vui lòng nhập :attribute khi :other là :value.',
    'required_if_accepted' => 'Vui lòng nhập :attribute khi :other được chấp nhận.',
    'required_if_declined' => 'Vui lòng nhập :attribute khi :other bị từ chối.',
    'required_unless' => 'Vui lòng nhập :attribute trừ khi :other nằm trong :values.',
    'required_with' => 'Vui lòng nhập :attribute khi có :values.',
    'required_with_all' => 'Vui lòng nhập :attribute khi có đủ :values.',
    'required_without' => 'Vui lòng nhập :attribute khi không có :values.',
    'required_without_all' => 'Vui lòng nhập :attribute khi không có bất kỳ giá trị nào trong :values.',
    'same' => ':attribute phải trùng với :other.',
    'size' => [
        'array' => ':attribute phải có đúng :size phần tử.',
        'file' => ':attribute phải có dung lượng đúng :size KB.',
        'numeric' => ':attribute phải bằng :size.',
        'string' => ':attribute phải có đúng :size ký tự.',
    ],
    'starts_with' => ':attribute phải bắt đầu bằng một trong: :values.',
    'string' => ':attribute phải là chuỗi ký tự.',
    'timezone' => ':attribute phải là múi giờ hợp lệ.',
    'unique' => ':attribute đã tồn tại.',
    'uploaded' => 'Tải :attribute lên thất bại.',
    'uppercase' => ':attribute phải viết hoa.',
    'url' => ':attribute không phải là URL hợp lệ.',
    'ulid' => ':attribute phải là ULID hợp lệ.',
    'uuid' => ':attribute phải là UUID hợp lệ.',

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | Thông báo riêng theo từng cặp "thuộc tính.rule". Ưu tiên viết message
    | ngay trong FormRequest tương ứng; chỉ đưa vào đây khi cần dùng lại ở
    | nhiều request.
    |
    */

    'custom' => [],

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Attributes
    |--------------------------------------------------------------------------
    |
    | Thay tên field kỹ thuật bằng tên tiếng Việt dễ đọc, để các message mặc
    | định ở trên đọc tự nhiên ("Địa chỉ chi tiết không được dài quá 255 ký tự"
    | thay vì "address_line không được dài quá 255 ký tự").
    |
    */

    'attributes' => [
        'address_line' => 'Địa chỉ chi tiết',
        'address_type' => 'Loại địa chỉ',
        'code' => 'Mã',
        'color_name' => 'Màu',
        'description' => 'Mô tả',
        'email' => 'Địa chỉ email',
        'height_cm' => 'Chiều cao (cm)',
        'image' => 'Ảnh',
        'images' => 'Danh sách ảnh',
        'is_active' => 'Trạng thái hoạt động',
        'is_default' => 'Đặt làm mặc định',
        'name' => 'Tên',
        'note' => 'Ghi chú',
        'password' => 'Mật khẩu',
        'password_confirmation' => 'Xác nhận mật khẩu',
        'phone' => 'Số điện thoại',
        'postal_code' => 'Mã bưu chính',
        'price' => 'Giá',
        'province' => 'Tỉnh/Thành phố',
        'quantity' => 'Số lượng',
        'status' => 'Trạng thái',
        'subject' => 'Chủ đề',
        'title' => 'Tiêu đề',
        'username' => 'Tên đăng nhập',
        'width_cm' => 'Chiều rộng (cm)',
    ],

];
