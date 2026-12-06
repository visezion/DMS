@include('errors.layout', [
    'code' => '429',
    'heading' => 'Too many requests',
    'message' => 'Too many attempts in a short time. Wait a minute and try again.',
])
