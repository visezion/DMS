@include('errors.layout', [
    'code' => '500',
    'heading' => 'Something went wrong',
    'message' => 'The server hit an unexpected error. Nothing you did caused it. Try again, and tell an administrator if it keeps happening.',
])
