@component('mail::message')
# Xác minh email

Xin chào {{ $user->name ?? 'bạn' }},

Mã xác minh của bạn là:

@component('mail::panel')
<strong style="font-size:24px;letter-spacing:3px">{{ $otp }}</strong>
@endcomponent

Mã có hiệu lực trong {{ $ttlMinutes }} phút.

Nếu bạn không đăng ký tài khoản, hãy bỏ qua email này.

Trân trọng,<br>
{{ config('app.name') }}
@endcomponent
