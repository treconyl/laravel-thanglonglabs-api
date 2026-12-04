@component('mail::message')
# Đặt lại mật khẩu

Xin chào {{ $user->name ?? 'bạn' }},

Chúng tôi nhận được yêu cầu đặt lại mật khẩu cho tài khoản của bạn.
Bấm nút bên dưới để đặt mật khẩu mới.

@component('mail::button', ['url' => $resetUrl])
Đặt lại mật khẩu
@endcomponent

Hoặc sao chép liên kết sau vào trình duyệt:

{{ $resetUrl }}

> Liên kết có hiệu lực trong {{ $ttlMinutes ?? 60 }} phút.

Nếu bạn không yêu cầu đặt lại mật khẩu, hãy bỏ qua email này.

Trân trọng,
{{ config('app.name') }}
@endcomponent
