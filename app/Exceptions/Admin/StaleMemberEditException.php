<?php

declare(strict_types=1);

namespace App\Exceptions\Admin;

use RuntimeException;

/** The member changed a field after the admin's Edit page loaded it, so nothing from this save was written. */
final class StaleMemberEditException extends RuntimeException
{
    /** @param list<string> $fields */
    public function __construct(public readonly array $fields)
    {
        parent::__construct('The member was changed by someone else while the edit form was open.');
    }
}
