<?php

namespace App\Http\Resources;

use App\Models\Implementation;
use App\Models\Notification;
use App\Models\NotificationTemplate;
use App\Notifications\BaseNotification;
use App\Notifications\Identities\Voucher\IdentityVoucherBudgetTransactionNotification;
use App\Services\EventLogService\Models\EventLog;
use Illuminate\Http\Request;
use Throwable;

/**
 * @property Notification $resource
 */
class NotificationResource extends BaseJsonResource
{
    public const array LOAD = [
        'event.event_log_relation',
        'system_notification.templates',
    ];

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @throws Throwable
     * @return array
     */
    public function toArray(Request $request): array
    {
        $event = $this->resource->event;
        $template = $this->getTemplate($event);
        $templateData = $this->resource->key === IdentityVoucherBudgetTransactionNotification::getKey()
            ? IdentityVoucherBudgetTransactionNotification::getTemplateData($event->data)
            : $event->data;
        $templateData = array_map(fn ($item) => is_array($item) ? '' : $item, $templateData);

        return array_merge([
            'id' => $this->resource->id,
            'type' => $this->resource->key,
            'seen' => $this->resource->read_at != null,
            'route' => $this->getDashboardRoute($event),
        ], $template ? [
            'title' => str_var_replace($template->title, $templateData),
            'description' => str_var_replace($template->content, $templateData),
        ] : [], $this->timestamps($this->resource, 'created_at'));
    }

    /**
     * @param EventLog $event
     * @throws Throwable
     * @return NotificationTemplate|null
     */
    public function getTemplate(EventLog $event): ?NotificationTemplate
    {
        try {
            return $this->resource->system_notification->findTemplate(
                Implementation::findAndMemo($event->data['implementation_key'] ?? Implementation::KEY_GENERAL),
                $event->event_log_relation?->fund_id ?? null,
                'database',
            );
        } catch (Throwable $e) {
            if ($logger = logger()) {
                $logger->error(sprintf('Could not find template for "%s" notification.', $this->resource->key));
            }

            throw $e;
        }
    }

    /**
     * @param EventLog $event
     * @return array|null
     */
    protected function getDashboardRoute(EventLog $event): ?array
    {
        $class = $this->resource->type;

        if (!is_string($class) || !class_exists($class) || !is_subclass_of($class, BaseNotification::class)) {
            return null;
        }

        $route = $class::getDashboardRoute($this->resource, $event);

        return $route ? [
            ...$route,
            'params' => (object) $route['params'],
            'query' => (object) $route['query'],
        ] : null;
    }
}
