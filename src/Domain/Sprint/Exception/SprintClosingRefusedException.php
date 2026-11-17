<?php

namespace App\Domain\Sprint\Exception;

use App\Service\Sprint\SprintClosingValidationResult;

/** The values entered at the sprint closing are refused (at least one violation); nothing was written. */
final class SprintClosingRefusedException extends \DomainException
{
    public const string CODE = 'sprint_closing_refused';

    public function __construct(private readonly SprintClosingValidationResult $result)
    {
        parent::__construct('The sprint cannot be closed: some entries are invalid.');
    }

    public function getResult(): SprintClosingValidationResult
    {
        return $this->result;
    }
}
