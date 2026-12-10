@include('errors.layout', [
    'code' => '404',
    'heading' => $heading ?? 'Page not found',
    'message' => $message ?? 'This page does not exist or has moved.',
])
