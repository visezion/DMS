@include('errors.layout', [
    'code' => '409',
    'heading' => 'Select an organisation first',
    'message' => 'No organisation is active for this request. Choose one, then try again.',
    'detail' => isset($exception) && method_exists($exception, 'getMessage') ? $exception->getMessage() : null,
])
