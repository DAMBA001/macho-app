<?php

namespace App\Services\Network;

use RuntimeException;

/**
 * A router setup or connection failure whose message is safe to show staff.
 */
class NetworkException extends RuntimeException {}
