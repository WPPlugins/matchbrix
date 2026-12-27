<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Database;

if (!defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Domain\Model\MatchResult;
use SupplierMatch\Domain\Model\PriorAllocation;

/**
 * Strictly append-only prepared $wpdb repository for smatch_match_run and smatch_allocation.
 */
final class MatchRunRepository
{
    /** @var object $wpdb */
    private $wpdb;

    /** @var string */
    private $matchRunTable;

    /** @var string */
    private $allocTable;

    /** @var string */
    private $invoiceTable;

    /** @var string */
    private $supplierTable;

    /** @var string */
    private $poTable;

    /** @var string */
    private $receiptTable;

    public function __construct($wpdb)
    {
        $this->wpdb = $wpdb;
        $p = $wpdb->prefix . 'smatch_';
        $this->matchRunTable = $p . 'match_run';
        $this->allocTable = $p . 'allocation';
        $this->invoiceTable = $p . 'invoice';
        $this->supplierTable = $p . 'suppliers';
        $this->poTable = $p . 'po';
        $this->receiptTable = $p . 'receipt';
    }

    /**
     * Lock prior committed allocations for the given po_line_ids in ascending id order.
     *
     * @param int[] $poLineIds
     * @return array<int, PriorAllocation[]> Map of po_line_id => PriorAllocation[]
     */
    public function lockAllocationsByPoLineIdsAsc(array $poLineIds, array $poLinesById): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $poLineIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === []) {
            return [];
        }
        sort($ids, SORT_NUMERIC);
        $wpdb = $this->wpdb;
        $grouped = [];
        foreach ($ids as $poLineId) {
            if (!isset($poLinesById[$poLineId])) {
                continue;
            }
            $poLine = $poLinesById[$poLineId];

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_allocation transactional lock
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id, po_line_id, receipt_id, qty_allocated_canonical
                     FROM %i
                     WHERE po_line_id = %d
                     ORDER BY id ASC
                     FOR UPDATE',
                    $this->allocTable,
                    $poLineId
                ),
                'ARRAY_A'
            );

            if (!is_array($rows)) {
                continue;
            }

            foreach ($rows as $row) {
                $grouped[$poLineId][] = new PriorAllocation(
                    (int) $row['receipt_id'],
                    (string) $poLine['po_ref_norm'],
                    (string) $poLine['po_line_ref_norm'],
                    Rational::fromDecimalString((string) $row['qty_allocated_canonical'])
                );
            }
        }
        return $grouped;
    }

    /**
     * Persist smatch_match_run and (if not HOLD) atomic smatch_allocation rows.
     *
     * @param array<string, int> $invoiceLineIdsByRefNorm
     * @param array<string, array{id: int, po_id: int}> $poLineDbByCompositeKey
     */
    public function recordMatchRunAndAllocations(
        int $invoiceId,
        int $supplierId,
        MatchResult $result,
        string $inputSnapshotHashHex,
        int $triggeredByUserId,
        array $invoiceLineIdsByRefNorm,
        array $poLineDbByCompositeKey,
        string $utcNow
    ): int {
        $evidenceJson = (string) json_encode($result->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $expectedNet = $result->getExpectedInvoiceNetMinor();
        $expectedNetInt = $expectedNet !== null ? $expectedNet : 0;
        $netDelta = $result->getHeaderVsExpectedNetDeltaMinor();
        $netDeltaInt = $netDelta !== null ? $netDelta : 0;
        $scale = $result->toArray()['minor_unit_scale'];
        $wpdb = $this->wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_match_run audit log insert
        $ok = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO %i
                 (invoice_id, supplier_id, rules_version, outcome, currency, minor_unit_scale,
                  invoice_subtotal_minor, expected_subtotal_minor, net_rounding_delta_minor,
                  evidence_json, input_snapshot_hash, triggered_by_user_id, created_at)
                 VALUES (%d, %d, %s, %s, %s, %d, %d, %d, %d, %s, UNHEX(%s), %d, %s)',
                $this->matchRunTable,
                $invoiceId,
                $supplierId,
                MatchResult::RULES_VERSION,
                $result->getOutcome(),
                $result->toArray()['currency'],
                $scale,
                $result->getInvoiceSubtotalMinor(),
                $expectedNetInt,
                $netDeltaInt,
                $evidenceJson,
                $inputSnapshotHashHex,
                $triggeredByUserId,
                $utcNow
            )
        );

        if ($ok === false) {
            throw new RuntimeException('Failed to insert match_run: ' . esc_html((string) $wpdb->last_error));
        }

        $matchRunId = (int) $wpdb->insert_id;

        if ($result->getOutcome() !== MatchResult::OUTCOME_HOLD) {
            foreach ($result->getAllocations() as $slice) {
                $invLineId = $invoiceLineIdsByRefNorm[$slice->getInvoiceLineRefNorm()];
                $poKey = $slice->getPoRefNorm() . "\x1f" . $slice->getPoLineRefNorm();
                $poLineMeta = $poLineDbByCompositeKey[$poKey];

                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_allocation insert
                $allocOk = $wpdb->query(
                    $wpdb->prepare(
                        'INSERT INTO %i
                         (match_run_id, invoice_id, invoice_line_id, po_id, po_line_id, receipt_id,
                          qty_allocated_canonical, amount_allocated, created_at)
                         VALUES (%d, %d, %d, %d, %d, %d, %s, %s, %s)',
                        $this->allocTable,
                        $matchRunId,
                        $invoiceId,
                        $invLineId,
                        $poLineMeta['po_id'],
                        $poLineMeta['id'],
                        $slice->getReceiptId(),
                        $slice->getQtyAllocatedCanonical()->formatFixed(6),
                        $slice->getAmountAllocatedFixed6(),
                        $utcNow
                    )
                );

                if ($allocOk === false) {
                    throw new RuntimeException('Failed to insert allocation: ' . esc_html((string) $wpdb->last_error));
                }
            }
        }

        return $matchRunId;
    }

    public function listHeldExceptions(int $limit = 500): array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_match_run exception report
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT i.id AS invoice_id, i.invoice_ref, i.invoice_date, i.currency,
                        i.subtotal_amount, i.total_amount, i.status,
                        s.supplier_code, s.name AS supplier_name,
                        mr.id AS match_run_id, mr.evidence_json, mr.net_rounding_delta_minor, mr.created_at
                 FROM %i i
                 INNER JOIN %i s ON s.id = i.supplier_id
                 INNER JOIN %i mr ON mr.id = i.latest_match_run_id
                 WHERE i.status = %s
                 ORDER BY mr.id DESC
                 LIMIT %d',
                $this->invoiceTable,
                $this->supplierTable,
                $this->matchRunTable,
                MatchResult::OUTCOME_HOLD,
                $limit
            ),
            'ARRAY_A'
        );
        return is_array($rows) ? $rows : [];
    }

    public function getDashboardCounts(): array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po table count
        $poCount = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i', $this->poTable)
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_receipt table count
        $receiptCount = (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i', $this->receiptTable)
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice status summary
        $statusRows = $wpdb->get_results(
            $wpdb->prepare('SELECT status, COUNT(*) AS cnt FROM %i GROUP BY status', $this->invoiceTable),
            'ARRAY_A'
        );

        $counts = [
            'po_count' => $poCount,
            'receipt_count' => $receiptCount,
            'pending' => 0,
            'matched' => 0,
            'matched_with_rounding' => 0,
            'hold' => 0,
        ];

        if (is_array($statusRows)) {
            foreach ($statusRows as $sr) {
                $st = strtoupper((string) $sr['status']);
                $cnt = (int) $sr['cnt'];
                if ($st === 'PENDING') {
                    $counts['pending'] = $cnt;
                } elseif ($st === 'MATCHED') {
                    $counts['matched'] = $cnt;
                } elseif ($st === 'MATCHED_WITH_ROUNDING') {
                    $counts['matched_with_rounding'] = $cnt;
                } elseif ($st === 'HOLD') {
                    $counts['hold'] = $cnt;
                }
            }
        }

        return $counts;
    }
}
