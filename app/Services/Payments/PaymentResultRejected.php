<?php

namespace App\Services\Payments;

/** A gateway result that does not match the payment it was applied to. */
class PaymentResultRejected extends PaymentException {}
