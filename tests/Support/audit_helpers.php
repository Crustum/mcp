<?php
declare(strict_types=1);

use Cake\Event\EventManager;
use Crustum\Mcp\Server\Audit\AuditRecorder;

/**
 * Collect dispatched audit records.
 *
 * @param array<int, array<string, mixed>> $records Collected records
 * @return callable Listener to detach after the test
 */
function collectAuditEvents(array &$records): callable
{
    $listener = static function (object $event) use (&$records): void {
        $records[] = $event->getData();
    };
    EventManager::instance()->on(AuditRecorder::EVENT_NAME, $listener);

    return $listener;
}

/**
 * Detach an audit event listener.
 *
 * @param callable $listener Listener from `collectAuditEvents()`
 * @return void
 */
function releaseAuditEvents(callable $listener): void
{
    EventManager::instance()->off(AuditRecorder::EVENT_NAME, $listener);
}
