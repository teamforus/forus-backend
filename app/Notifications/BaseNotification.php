<?php

namespace App\Notifications;

use App\Mail\ImplementationMail;
use App\Models\Identity;
use App\Models\Implementation;
use App\Models\Notification as NotificationModel;
use App\Models\SystemNotification;
use App\Services\EventLogService\Models\EventLog;
use App\Services\Forus\Notification\NotificationService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Throwable;

abstract class BaseNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const string SCOPE_WEBSHOP = 'webshop';
    public const string SCOPE_SPONSOR = 'sponsor';
    public const string SCOPE_PROVIDER = 'provider';
    public const string SCOPE_VALIDATOR = 'validator';

    public const array VARIABLES = [
        'notifications_identities.added_employee' => [
            'dashboard_auth_button', 'employee_roles', 'organization_name',
            'download_me_app_link', 'download_me_app_button',
        ],
        'notifications_identities.changed_employee_roles' => [
            'employee_roles', 'organization_name',
        ],
        'notifications_identities.removed_employee' => [
            'organization_name',
        ],
        'notifications_fund_providers.approved_budget' => [
            'fund_name', 'provider_dashboard_link', 'provider_dashboard_button',
            'provider_name', 'sponsor_name',
        ],
        'notifications_fund_providers.approved_products' => [
            'fund_name',
        ],
        'notifications_fund_providers.revoked_products' => [
            'fund_name',
        ],
        'notifications_fund_providers.sponsor_message' => [
            'product_name', 'sponsor_name',
        ],
        'notifications_identities.requester_provider_approved_budget' => [
            'fund_name', 'provider_name', 'sponsor_name',
        ],
        'notifications_identities.requester_provider_approved_products' => [
            'fund_name', 'provider_name', 'sponsor_name',
        ],
        'notifications_fund_requests.created_validator_employee' => [
            'fund_name',
        ],
        'notifications_identities.fund_request_created' => [
            'fund_name', 'sponsor_name', 'webshop_button',
        ],
        'notifications_identities.fund_request_denied' => [
            'fund_name', 'fund_request_note', 'fund_request_state', 'sponsor_email',
            'sponsor_name', 'sponsor_phone',
        ],
        'notifications_identities.fund_request_approved' => [
            'app_link', 'fund_name', 'sponsor_name', 'webshop_button', 'webshop_link',
        ],
        'notifications_identities.fund_request_disregarded' => [
            'fund_name', 'sponsor_email', 'sponsor_name', 'sponsor_phone',
        ],
        'notifications_identities.fund_request_feedback_requested' => [
            'fund_name', 'sponsor_name', 'webshop_clarification_link', 'webshop_clarification_button',
        ],
        'notifications_identities.fund_request_clarification_updated' => [
            'fund_name', 'sponsor_name', 'webshop_clarification_link', 'webshop_clarification_button',
        ],
        'notifications_identities.fund_request_clarification_closed' => [
            'fund_name', 'sponsor_name', 'webshop_clarification_link', 'webshop_clarification_button',
        ],
        'notifications_identities.reimbursement_submitted' => [
            'app_link', 'fund_name', 'sponsor_name', 'webshop_button', 'webshop_link',
        ],
        'notifications_identities.reimbursement_approved' => [
            'app_link', 'fund_name', 'sponsor_name', 'webshop_button', 'webshop_link',
        ],
        'notifications_identities.reimbursement_declined' => [
            'app_link', 'fund_name', 'sponsor_name', 'webshop_button', 'webshop_link',
        ],
        'notifications_funds.created' => [
            'fund_name',
        ],
        'notifications_funds.started' => [
            'fund_name',
        ],
        'notifications_funds.ended' => [
            'fund_end_date_locale', 'fund_name', 'fund_start_date_locale',
        ],
        'notifications_funds.expiring' => [
            'fund_end_date_locale', 'fund_name',
        ],
        'notifications_funds.product_added' => [
            'fund_name', 'provider_name',
        ],
        'notifications_funds.provider_applied' => [
            'fund_name', 'provider_name', 'sponsor_dashboard_button', 'sponsor_dashboard_link',
            'sponsor_name',
        ],
        'notifications_funds.provider_message' => [
            'fund_name', 'product_name', 'provider_name',
        ],
        'notifications_funds.balance_low' => [
            'fund_budget_left_locale', 'fund_name', 'fund_notification_amount_locale',
            'sponsor_name', 'fund_transaction_costs', 'fund_transaction_costs_locale',
        ],
        'notifications_funds.balance_supplied' => [
            'fund_name', 'fund_top_up_amount_locale',
        ],
        'notifications_identities.product_reservation_created' => [
            'product_name',
        ],
        'notifications_identities.product_reservation_accepted' => [
            'product_name', 'provider_name', 'provider_note',
        ],
        'notifications_identities.product_reservation_canceled' => [
            'product_name', 'provider_note',
        ],
        'notifications_identities.product_reservation_rejected' => [
            'product_name', 'provider_name', 'provider_note',
        ],
        'notifications_identities.product_reservation_message' => [
            'product_name', 'provider_name', 'provider_message',
        ],
        'notifications_products.approved' => [
            'fund_name', 'product_name', 'sponsor_name',
        ],
        'notifications_products.expired' => [
            'product_name',
        ],
        'notifications_products.reserved' => [
            'expiration_date', 'product_name',
        ],
        'notifications_products.reservation_canceled' => [
            'product_name',
        ],
        'notifications_products.revoked' => [
            'fund_name', 'product_name', 'sponsor_name',
        ],
        'notifications_products.sold_out' => [
            'product_name', 'provider_dashboard_button', 'provider_dashboard_link',
        ],
        'notifications_identities.product_voucher_shared' => [
            'product_name', 'provider_name', 'qr_token', 'requester_email',
            'voucher_share_message',
        ],
        'notifications_identities.identity_voucher_assigned_budget' => [
            'fund_name', 'qr_token', 'voucher_amount_locale', 'voucher_expire_date_locale',
            'webshop_link', 'webshop_button',
        ],
        'notifications_identities.identity_voucher_assigned_product' => [
            'implementation_name', 'product_name', 'provider_email', 'provider_name',
            'provider_phone', 'qr_token', 'sponsor_name', 'voucher_expire_date_locale',
        ],
        'notifications_identities.product_voucher_added' => [
            'product_name', 'provider_name', 'voucher_amount_locale',
            'voucher_expire_date_locale',
        ],
        'notifications_identities.product_voucher_reserved' => [
            'product_name', 'product_price_locale', 'provider_email', 'provider_name',
            'provider_phone', 'qr_token', 'voucher_expire_date_locale',
        ],
        'notifications_identities.voucher_added_budget' => [
            'fund_name', 'voucher_amount_locale', 'voucher_expire_date_locale',
        ],
        'notifications_identities.voucher_deactivated' => [
            'deactivation_date_locale', 'fund_name',
            'sponsor_email', 'sponsor_name', 'sponsor_phone',
        ],
        'notifications_identities.budget_voucher_expired' => [
            'fund_name',
        ],
        'notifications_identities.product_voucher_expired' => [
            'fund_name',
        ],
        'notifications_identities.voucher_expire_soon_budget' => [
            'fund_end_date_locale', 'fund_end_date_minus1_locale', 'fund_name', 'fund_start_year',
            'webshop_link', 'webshop_button', 'sponsor_email', 'sponsor_name', 'sponsor_phone',
        ],
        'notifications_identities.voucher_expire_soon_product' => [
            'fund_name',
        ],
        'notifications_identities.voucher_physical_card_requested' => [
            'address', 'city', 'fund_name', 'house', 'house_addition',
            'postcode', 'sponsor_email', 'sponsor_phone',
        ],
        'notifications_identities.voucher_shared_by_email' => [
            'fund_name',
        ],
        'notifications_identities.product_voucher_shared_by_email' => [
            'fund_name', 'product_name', 'provider_name',
        ],
        'notifications_identities.sponsor_voucher_shared_by_email' => [
            'fund_name',
        ],
        'notifications_identities.sponsor_product_voucher_shared_by_email' => [
            'fund_name', 'product_name', 'provider_name',
        ],
        'notifications_identities.voucher_budget_transaction' => [
            'amount', 'fund_name', 'voucher_amount_locale',
        ],
        'notifications_identities.product_voucher_transaction' => [
            'product_name',
        ],
        'notifications_fund_providers.bunq_transaction_success' => [
            'voucher_transaction_amount_locale',
        ],
        'notifications_identities.requester_sponsor_custom_notification' => [
            'fund_name', 'sponsor_name', 'webshop_link', 'webshop_button',
        ],
    ];

    protected static ?string $key;
    protected static ?string $scope;
    protected static ?string $pushKey;

    protected ?EventLog $eventLog;
    protected array $meta = [];
    protected ?Implementation $implementation;

    /**
     * Create a new notification instance.
     *
     * BaseNotification constructor.
     * @param EventLog|null $eventLog
     * @param array $meta
     * @param Implementation|null $implementation
     */
    public function __construct(
        ?EventLog $eventLog,
        array $meta = [],
        ?Implementation $implementation = null
    ) {
        $this->eventLog = $eventLog;
        $this->meta = array_merge($this->meta, $meta);
        $this->queue = config('forus.notifications.notifications_queue_name');
        $this->implementation = $implementation;
    }

    /**
     * @param string|null $key
     * @return array
     */
    public static function getVariables(?string $key = null): array
    {
        return array_merge(static::VARIABLES[$key ?: static::$key] ?? [], [
            'email_logo', 'email_signature',
        ]);
    }

    /**
     * @return string|null
     */
    public static function getKey(): ?string
    {
        return static::$key;
    }

    /**
     * @return string|null
     */
    public static function getScope(): ?string
    {
        return static::$scope;
    }

    /**
     * @return string|null
     */
    public static function getPushKey(): ?string
    {
        return static::$pushKey;
    }

    /**
     * @param array $eventData
     * @return array
     */
    public static function getTemplateData(array $eventData): array
    {
        return $eventData;
    }

    /**
     * @param NotificationModel $notification
     * @param EventLog $event
     * @return array{name: string, params: array, query: array}|null
     */
    public static function getDashboardRoute(NotificationModel $notification, EventLog $event): ?array
    {
        return null;
    }

    /**
     * @return array
     */
    public function getChannels(): array
    {
        return SystemNotification::findByKey(static::$key)
            ?->channels($this->getImplementation(Implementation::general()), $this->getFundId()) ?? [];
    }

    /**
     * @return NotificationService
     */
    public function getNotificationService(): NotificationService
    {
        return resolve('forus.services.notification');
    }

    /**
     * @param string $email
     * @param Mailable $mailable
     * @param ?EventLog $eventLog
     * @return bool
     */
    public function sendMailNotification(
        string $email,
        Mailable $mailable,
        ?EventLog $eventLog = null,
    ): bool {
        if ($mailable instanceof ImplementationMail) {
            $mailable->setEventLog($eventLog);
            $mailable->setPreferencesLink($this->implementation?->makePreferencesLink(static::$scope));
        }

        return $this->getNotificationService()->sendMailNotification($email, $mailable);
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array
     * @noinspection PhpUnused
     */
    public function via(): array
    {
        $channelKeys = $this->getChannels();
        $channels = in_array('database', $channelKeys) ? ['database'] : [];

        if (in_array('mail', $channelKeys)) {
            $channels[] = MailChannel::class;
        }

        if (in_array('push', $channelKeys) && !Config::get('forus.notifications.disable_push', false)) {
            $channels[] = PushChannel::class;
        }

        return $this->eventLog ? $channels : [];
    }

    /**
     * Serialize and save the notification in the database.
     *
     * @return string[]
     * @noinspection PhpUnused
     */
    public function toDatabase(): array
    {
        return [
            'key' => static::$key,
            'scope' => static::$scope,
            'event_id' => $this->eventLog->id,
            ...$this->meta,
        ];
    }

    /**
     * Get the mail representation of the notification.
     *
     * @param Identity $identity
     * @return void
     */
    public function toMail(Identity $identity): void
    {
    }

    /**
     * Get the mail representation of the notification.
     *
     * @param Identity $identity
     * @return void
     */
    public function toPush(Identity $identity): void
    {
        $template = SystemNotification::findByKey(static::getKey())->findTemplate(
            $this->getImplementation(Implementation::general()),
            $this->getFundId(),
            'push',
        );

        $templateData = static::getTemplateData($this->eventLog->data);

        $this->getNotificationService()->sendPushNotification(
            $identity->address,
            str_var_replace($template->title, $templateData),
            str_var_replace($template->content, $templateData),
            static::getPushKey()
        );
    }

    /**
     * @return int|null
     */
    public function getFundId(): ?int
    {
        return $this->eventLog?->event_log_relation?->fund_id;
    }

    /**
     * @param Implementation $fallback
     * @return Implementation|null
     */
    public function getImplementation(Implementation $fallback): ?Implementation
    {
        return $this->implementation ?? $fallback;
    }

    /**
     * Generate and send notifications for EventLog instance.
     *
     * @param EventLog $event
     * @return bool Whether dispatch succeeded or was deferred until commit.
     */
    public static function send(EventLog $event): bool
    {
        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => static::dispatchNotification($event));

            return true;
        }

        return static::dispatchNotification($event);
    }

    /**
     * Get additional data to store in notification.
     *
     * @param Model $loggable
     * @throws Exception
     * @return array
     */
    abstract public static function getMeta(mixed $loggable): array;

    /**
     * Get identities which are eligible for the notification.
     *
     * @param Model $loggable
     * @param EventLog $eventLog
     * @throws Exception
     * @return Collection
     */
    abstract public static function eligibleIdentities(mixed $loggable, EventLog $eventLog): Collection;

    /**
     * @param string $name
     * @param array $params
     * @param array $query
     * @return array{name: string, params: array, query: array}|null
     */
    protected static function makeDashboardRoute(string $name, array $params, array $query = []): ?array
    {
        foreach (array_merge($params, $query) as $value) {
            if (empty($value)) {
                return null;
            }
        }

        return compact('name', 'params', 'query');
    }

    /**
     * @param EventLog $event
     * @return bool
     */
    private static function dispatchNotification(EventLog $event): bool
    {
        try {
            $implementation = Implementation::byKey($event->data['implementation_key']);
            $identities = static::eligibleIdentities($event->loggable, $event);
            $notification = new static($event, static::getMeta($event->loggable), $implementation);

            \Illuminate\Support\Facades\Notification::send($identities, $notification);
        } catch (Throwable $e) {
            if ($logger = logger()) {
                $logger->error(sprintf(
                    "Unable to create notification:\n %s \n %s \n %s",
                    $e->getMessage(),
                    $e->getFile() . ': ' . $e->getLine(),
                    $e->getTraceAsString()
                ));
            }

            return false;
        }

        return true;
    }
}
