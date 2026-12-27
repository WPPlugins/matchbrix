<?php

declare(strict_types=1);

namespace SupplierMatch\WordPress;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Dedicated least-privilege capabilities for Matchbrix admin actions.
 */
final class Capabilities
{
    public const VIEW_MATCHES = 'view_supplier_matches';
    public const EDIT_DOCUMENTS = 'edit_supplier_documents';
    public const RECONCILE_INVOICES = 'reconcile_supplier_invoices';

    /** @var string[] */
    private const ALL = [
        self::VIEW_MATCHES,
        self::EDIT_DOCUMENTS,
        self::RECONCILE_INVOICES,
    ];

    /** @var string[] */
    private const TARGET_ROLES = [
        'administrator',
        'shop_manager',
    ];

    public static function register(): void
    {
        if (!function_exists('get_role')) {
            return;
        }
        foreach (self::TARGET_ROLES as $roleName) {
            $role = get_role($roleName);
            if ($role === null) {
                continue;
            }
            foreach (self::ALL as $cap) {
                if (!$role->has_cap($cap)) {
                    $role->add_cap($cap);
                }
            }
        }
    }

    public static function ensureRegistered(): void
    {
        if (!function_exists('get_role')) {
            return;
        }
        foreach (self::TARGET_ROLES as $roleName) {
            $role = get_role($roleName);
            if ($role === null) {
                continue;
            }
            foreach (self::ALL as $cap) {
                if (!$role->has_cap($cap)) {
                    $role->add_cap($cap);
                }
            }
        }
    }

    public static function remove(): void
    {
        if (!function_exists('get_role')) {
            return;
        }
        foreach (self::TARGET_ROLES as $roleName) {
            $role = get_role($roleName);
            if ($role === null) {
                continue;
            }
            foreach (self::ALL as $cap) {
                if ($role->has_cap($cap)) {
                    $role->remove_cap($cap);
                }
            }
        }
    }
}
