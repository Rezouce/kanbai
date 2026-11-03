<?php

namespace App\Domain\Task;

use App\Domain\Task\Exception\InvalidTaskTitleException;

/**
 * The task title rule shared by creation and editing: trimmed, 1..255 characters.
 */
final class TaskTitle
{
    public const int MAX_LENGTH = 255;

    /**
     * @return string the trimmed title
     *
     * @throws InvalidTaskTitleException
     */
    public static function normalize(string $title): string
    {
        $title = trim($title);
        if ('' === $title) {
            throw InvalidTaskTitleException::blank();
        }
        if (mb_strlen($title) > self::MAX_LENGTH) {
            throw InvalidTaskTitleException::tooLong(self::MAX_LENGTH);
        }

        return $title;
    }
}
