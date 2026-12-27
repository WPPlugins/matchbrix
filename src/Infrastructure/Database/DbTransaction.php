<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Database;

if (!defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use Throwable;

/**
 * InnoDB transaction helper with automatic rollback and bounded deadlock retry.
 */
final class DbTransaction
{
    private const MAX_ATTEMPTS = 3;

    /** @var object $wpdb */
    private $wpdb;

    public function __construct($wpdb)
    {
        $this->wpdb = $wpdb;
    }

    /**
     * Execute callable atomically inside START TRANSACTION ... COMMIT.
     *
     * Retries up to MAX_ATTEMPTS only on InnoDB transient deadlock (1213) or
     * lock-wait timeout (1205) errors after rolling back completely.
     *
     * @return mixed
     */
    public function run(callable $callback)
    {
        $wpdb = $this->wpdb;
        $attempt = 0;
        while (true) {
            $attempt++;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit InnoDB transaction control
            $started = $wpdb->query('START TRANSACTION');
            if ($started === false) {
                throw new RuntimeException('Failed to start database transaction: ' . esc_html((string) $wpdb->last_error));
            }

            try {
                $result = $callback();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit InnoDB transaction control
                $committed = $wpdb->query('COMMIT');
                if ($committed === false) {
                    $err = (string) $wpdb->last_error;
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit InnoDB transaction control
                    $wpdb->query('ROLLBACK');
                    if ($attempt < self::MAX_ATTEMPTS && $this->isTransientLockError($err)) {
                        $this->backoff();
                        continue;
                    }
                    throw new RuntimeException('Database commit failed: ' . esc_html((string) $err));
                }
                return $result;
            } catch (Throwable $exc) {
                $lastErr = (string) $wpdb->last_error;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit InnoDB transaction control
                $wpdb->query('ROLLBACK');
                if (
                    $attempt < self::MAX_ATTEMPTS
                    && ($this->isTransientLockError($lastErr) || $this->isTransientLockError($exc->getMessage()))
                ) {
                    $this->backoff();
                    continue;
                }
                throw $exc;
            }
        }
    }

    private function isTransientLockError(string $message): bool
    {
        if ($message === '') {
            return false;
        }
        return strpos($message, '1213') !== false
            || strpos($message, '1205') !== false
            || stripos($message, 'Deadlock found') !== false
            || stripos($message, 'Lock wait timeout') !== false
            || strpos($message, '40001') !== false;
    }

    private function backoff(): void
    {
        usleep(random_int(25000, 90000));
    }
}
