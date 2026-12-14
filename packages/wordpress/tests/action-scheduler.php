<?php

// Action Scheduler's public functions, recording jobs instead of storing them.

declare(strict_types=1);

/** @param array<mixed> $args */
function as_enqueue_async_action(string $hook, array $args = [], string $group = ''): int
{
    return as_schedule_single_action(0, $hook, $args, $group);
}

/** @param array<mixed> $args */
function as_schedule_single_action(int $timestamp, string $hook, array $args = [], string $group = ''): int
{
    return array_push(Site::$actions, [$timestamp, $hook, $args, $group]);
}

function as_unschedule_all_actions(string $hook): void
{
    Site::$actions = array_values(array_filter(Site::$actions, static fn (array $action) => $action[1] !== $hook));
}
