<?php

namespace App\Contracts;

use App\Data\AccessDecision;
use App\Data\AccessRequest;

interface AccessAuthorizer
{
    /** Decide whether a login may proceed and which RADIUS attributes to return. */
    public function authorize(AccessRequest $request): AccessDecision;
}
