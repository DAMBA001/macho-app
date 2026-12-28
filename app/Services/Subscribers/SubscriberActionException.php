<?php

namespace App\Services\Subscribers;

use DomainException;

/** The subscriber's current state does not allow the requested action. */
class SubscriberActionException extends DomainException {}
