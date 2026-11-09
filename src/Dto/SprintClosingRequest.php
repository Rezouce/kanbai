<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /api/teams/{id}/active-sprint/closing: the entries of closing-validation plus
 * {"confirmed": true}. "confirmed" is untyped on purpose: the strict check (=== true) is done
 * after the business refusals. Treat it as immutable.
 */
final class SprintClosingRequest
{
    /** @var list<SprintClosingEntryRequest> */
    #[Assert\Valid]
    public array $tasks = [];

    public mixed $confirmed = null;
}
