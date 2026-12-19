<?php

namespace App\Support;

use App\Integrations\EventCatalog;

/**
 * Words for the keys of the automation pages (workflow and run statuses, triggers). Each result is a phrase the Turkish dictionary
 * knows, so the page translates it as a whole instead of showing "published" or "schedule" next to Turkish text.
 */
final class AutomationLabels
{
    /** A workflow, run or step status as a capitalised phrase ("awaiting_approval" becomes "Waiting for approval"). */
    public static function status(?string $status): string
    {
        $status = (string) $status;

        return match ($status) {
            'awaiting_approval' => 'Waiting for approval',
            'timed_out' => 'Timed out',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    /** What starts a workflow, as a short phrase: "On a schedule", "When something happens: Device offline", "By hand". */
    public static function trigger(?string $type, ?string $event = null): string
    {
        return match ((string) $type) {
            'schedule' => 'On a schedule',
            'event' => 'When an event happens',
            'manual' => 'By hand',
            default => ucfirst(str_replace('_', ' ', (string) $type)),
        };
    }

    /** The event of an event trigger as words (the catalog label), or the key made readable. */
    public static function event(?string $event): string
    {
        $event = (string) $event;

        return (string) (EventCatalog::all()[$event]['label'] ?? EnumLabel::words(str_replace('.', '_', $event)));
    }

    /** The words of a step action key: "notify" becomes "Send a notification" (the label of the action registry), or the key made readable. */
    public static function action(?string $action): string
    {
        $action = (string) $action;
        $registry = app(\App\Services\Automation\ActionRegistry::class);

        return $registry->has($action) ? $registry->get($action)->label() : ucfirst(str_replace(['.', '_'], ' ', $action));
    }
}
