<?php

use App\Models\Permission;
use App\Modules\DCP\Enums\DCPEventType;

return [
    'dcp_order' => [
        'permissions' => [Permission::MANAGE_IDENTITIES],
        'events' => [
            DCPEventType::CREATED->value, DCPEventType::UPDATED->value, DCPEventType::SENDING->value,
            DCPEventType::ACCEPTED->value, DCPEventType::REJECTED->value, DCPEventType::UNKNOWN->value,
            DCPEventType::BLOCKED->value, DCPEventType::STATUS_CHANGED->value,
        ],
    ],
    'dcp_order_bulk' => [
        'permissions' => [Permission::MANAGE_IDENTITIES],
        'events' => [DCPEventType::BULK_APPROVED->value],
    ],
    'bank_connection' => [
        'permissions' => [
            Permission::MANAGE_BANK_CONNECTIONS,
        ],
        'events' => [
            'disabled',
            'monetary_account_changed',
            'replaced',
            'disabled_invalid',
            'activated',
            'created',
            'rejected',
        ],
    ],

    'voucher' => [
        'permissions' => [
            Permission::MANAGE_VOUCHERS,
        ],
        'events' => [
            'created_budget',
            'created_product',
            'expired',
            'assigned',
            'activated',
            'deactivated',
            'transaction',
            'transaction_product',
            'physical_card_requested',
            'expiring_soon_budget',
            'expiring_soon_product',
            'limit_multiplier_changed',

            // 'shared',
            // 'shared_by_email',
        ],
    ],

    'employees' => [
        'permissions' => [
            Permission::MANAGE_EMPLOYEES,
        ],
        'events' => [
            'created',
            'updated',
            'deleted',
        ],
    ],

    'bi_connection' => [
        'permissions' => [Permission::MANAGE_BI_CONNECTION],
        'events' => [
            'created',
            'replaced',
        ],
    ],

    'implementation' => [
        'permissions' => [Permission::MANAGE_IMPLEMENTATION],
        'events' => [
            'digid_enabled',
            'digid_disabled',
            'digid_details_changed',
        ],
    ],

    'mollie_connection' => [
        'permissions' => [Permission::MANAGE_PAYMENT_METHODS],
        'events' => [
            'created',
            'completed',
            'deleted',
            'current_profile_changed',
        ],
    ],

    'identity_provider_connection' => [
        // Without permissions only the owner of the organization can see the events.
        'permissions' => [],
        'events' => [
            'connection_connected',
            'connection_paused',
            'connection_resumed',
            'connection_disconnected',
        ],
    ],

    'voucher_transaction_bulk' => [
        'permissions' => [Permission::MANAGE_TRANSACTION_BULKS],
        'events' => [
            'exported',
        ],
    ],

    'organization' => [
        'permissions' => [
            Permission::MANAGE_ORGANIZATION,
        ],
        'events' => [
            'name_changed',
            'kvk_changed',
            'iban_changed',
            'btw_changed',
            'email_changed',
            'email_public_changed',
            'phone_changed',
            'phone_public_changed',
            'website_changed',
            'website_public_changed',
            'business_type_changed',
            'logo_changed',
            'ownership_transferred',
            'auth_2fa_policy_changed',
            'auth_2fa_remember_ip_changed',
            'auth_2fa_restrict_bi_connections_changed',
            'auth_2fa_funds_policy_changed',
            'auth_2fa_funds_remember_ip_changed',
            'auth_2fa_funds_restrict_emails_changed',
            'auth_2fa_funds_restrict_auth_sessions_changed',
            'auth_2fa_funds_restrict_reimbursements_changed',
            'identities_exported',
            'fund_requests_exported',
            'reimbursements_exported',
            'transactions_exported',
            'transaction_bulks_exported',
            'prevalidations_exported',
            'reservations_exported',
            'providers_exported',
            'provider_finances_exported',
            'provider_transactions_exported',
            'employees_exported',
            'fund_finances_exported',
            'event_logs_exported',

            // 'created',
            // 'updated',
        ],
    ],

    'fund' => [
        'permissions' => [
            Permission::VIEW_FUNDS,
        ],
        'events' => [
            'created',
            'vouchers_exported',
            'balance_low',
            'balance_supplied',
            'fund_started',
            'fund_ended',
            'fund_expiring',
            'archived',
            'unarchived',
            'balance_updated_by_bank_connection',
            'fund_identities_exported',
            'backoffice_enabled',
            'backoffice_disabled',
            'backoffice_api_address_added',
            'backoffice_api_address_changed',
            'backoffice_api_address_removed',
            'backoffice_certificate_added',
            'backoffice_certificate_changed',
            'backoffice_certificate_removed',

            // 'provider_applied',
            // 'provider_replied',
            // 'provider_approved_products',
            // 'provider_approved_budget',
            // 'provider_revoked_products',
            // 'provider_revoked_budget',
            // 'fund_product_added',
            // 'fund_product_approved',
            // 'fund_product_revoked',
        ],
    ],
];
