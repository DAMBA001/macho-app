<?php

namespace App\Services\Payments;

use DomainException;

/** A payment action that cannot be carried out in the current state. */
class PaymentException extends DomainException {}
