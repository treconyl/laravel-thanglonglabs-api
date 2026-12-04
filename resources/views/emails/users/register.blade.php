@component('mail::message')
# Chào mừng {{ $user->name }},

Cảm ơn bạn đã đăng ký tại **{{ config('app.name') }}**.

Tài khoản của bạn đã được tạo thành công.

Nếu cần hỗ trợ, đội ngũ của chúng tôi luôn sẵn sàng giúp bạn.

Trân trọng,
{{ config('app.name') }}
@endcomponent
