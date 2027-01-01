@include('errors.layout', [
    'code' => '403',
    'heading' => 'Access denied',
    'message' => 'You do not have permission to open this page. Ask an administrator if you think you should.',
    // The bare "Forbidden" of a permission check adds nothing to the heading; a specific reason is still shown.
    'detail' => isset($exception) && method_exists($exception, 'getMessage') && ! in_array(trim((string) $exception->getMessage()), ['', 'Forbidden'], true) ? $exception->getMessage() : null,
])
