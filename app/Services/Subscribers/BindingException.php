<?php

namespace App\Services\Subscribers;

use RuntimeException;

/** A binding failure whose message is safe to show staff. */
class BindingException extends RuntimeException {}
