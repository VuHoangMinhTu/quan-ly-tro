<?php

return [
    'token_days' => max(1, (int) env('SECURITY_TOKEN_DAYS', 7)),
    'limits' => [
        'login_ip' => (int) env('SECURITY_LOGIN_IP', 30),
        'login_failures' => (int) env('SECURITY_LOGIN_FAILURES', 5),
        'register_ip' => (int) env('SECURITY_REGISTER_IP', 3),
        'forgot_ip' => (int) env('SECURITY_FORGOT_IP', 15),
        'forgot_email' => (int) env('SECURITY_FORGOT_EMAIL', 3),
        'resend_ip' => (int) env('SECURITY_RESEND_IP', 12),
        'resend_email' => (int) env('SECURITY_RESEND_EMAIL', 3),
        'reset_ip' => (int) env('SECURITY_RESET_IP', 15),
        'reset_email' => (int) env('SECURITY_RESET_EMAIL', 5),
        'google_redirect_ip' => (int) env('SECURITY_GOOGLE_REDIRECT_IP', 15),
        'google_callback_ip' => (int) env('SECURITY_GOOGLE_CALLBACK_IP', 30),
        'google_exchange_ip' => (int) env('SECURITY_GOOGLE_EXCHANGE_IP', 20),
        'api_user' => (int) env('SECURITY_API_USER', 120),
        'bulk_user' => (int) env('SECURITY_BULK_USER', 5),
        'export_user' => (int) env('SECURITY_EXPORT_USER', 10),
    ],
];
