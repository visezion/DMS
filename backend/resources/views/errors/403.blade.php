@include('errors.layout', [
    'code' => '403',
    'heading' => 'Access denied',
    'message' => 'You do not have permission to open this page. Ask an administrator if you think you should.',
    'detail' => isset($exception) && method_exists($exception, 'getMessage') ? $exception->getMessage() : null,
])
