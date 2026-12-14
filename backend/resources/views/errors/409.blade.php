@include('errors.layout', [
    'code' => '409',
    'heading' => 'Select an organization first',
    'message' => 'No organization is active for this request. Choose one, then try again.',
    'detail' => isset($exception) && method_exists($exception, 'getMessage') ? $exception->getMessage() : null,
])
