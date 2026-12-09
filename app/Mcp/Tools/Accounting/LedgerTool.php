<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Mcp\Tools\Accounting;

use App\Dolibarr\Contracts\SqlGateway;
use App\Dolibarr\Exceptions\SqlUnavailableException;
use App\Enums\ToolCategory;
use App\Mcp\Tools\DolibarrTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * A tool reading the general ledger, llx_accounting_bookkeeping, with the
 * right the Dolibarr ledger and balance pages check.
 *
 * Dolibarr never shares accounting between entities, so every query is
 * restricted to the configured one. Entries are read whether or not they
 * are validated (locked) in Dolibarr.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
abstract class LedgerTool extends DolibarrTool
{
    /**
     * Default page size.
     */
    protected const LEDGER_LIMIT = 50;

    /**
     * {@inheritDoc}
     */
    public function category(): ToolCategory
    {
        return ToolCategory::Accounting;
    }

    /**
     * {@inheritDoc}
     */
    public function requiredRights(): array
    {
        return ['accounting.mouvements.lire'];
    }

    /**
     * Period and account filters shared by the ledger tools.
     *
     * @return array<string, Type>
     */
    protected function periodParameters(JsonSchema $schema, string $accountExample): array
    {
        return [
            'date_from' => $schema->string()
                ->format('date')
                ->description('First document date included, YYYY-MM-DD'),
            'date_to' => $schema->string()
                ->format('date')
                ->description('Last document date included, YYYY-MM-DD'),
            'account' => $schema->string()
                ->max(32)
                ->description("Account number or prefix: '{$accountExample}' covers every account starting with {$accountExample}"),
        ];
    }

    /**
     * Journal filter shared by the ledger tools.
     *
     * @return array<string, Type>
     */
    protected function journalParameter(JsonSchema $schema): array
    {
        return [
            'journal' => $schema->string()
                ->max(32)
                ->description('Journal code, exactly (e.g. VT, AC, BQ, OD)'),
        ];
    }

    /**
     * Limit and page parameters.
     *
     * @return array<string, Type>
     */
    protected function pageParameters(JsonSchema $schema, string $items): array
    {
        return [
            'limit' => $schema->integer()
                ->min(1)
                ->max(self::MAX_LIMIT)
                ->description(sprintf('Maximum number of %s to return, from 1 to %d (default: %d)', $items, self::MAX_LIMIT, static::LEDGER_LIMIT))
                ->default(static::LEDGER_LIMIT),
            'page' => $schema->integer()
                ->min(1)
                ->max(self::MAX_PAGE)
                ->description('Page number, from 1 (default: 1)')
                ->default(1),
        ];
    }

    /**
     * WHERE conditions on the ledger, aliased t, for the filters of the
     * request, with their bindings. Text filters are literal: LIKE
     * wildcards typed by the caller match themselves.
     *
     * @return array{0: string, 1: list<int|string>}
     *
     * @throws ValidationException when the period ends before it starts
     */
    protected function ledgerConditions(Request $request, SqlGateway $sql): array
    {
        $from = $request->string('date_from')->toString();
        $to = $request->string('date_to')->toString();

        if ($from !== '' && $to !== '' && $from > $to) {
            throw ValidationException::withMessages(['date_to' => 'The date_to argument must not be before date_from.']);
        }

        $conditions = ['t.entity = ?'];
        $bindings = [$sql->entity()];

        $filters = [
            'date_from' => ['t.doc_date >= ?', $from],
            'date_to' => ['t.doc_date <= ?', $to],
            'account' => ['t.numero_compte LIKE ?', $this->startingWith($request->string('account')->trim()->toString())],
            'subledger_account' => ['t.subledger_account LIKE ?', $this->startingWith($request->string('subledger_account')->trim()->toString())],
            'journal' => ['t.code_journal = ?', $request->string('journal')->trim()->toString()],
        ];

        foreach ($filters as $name => [$condition, $value]) {
            if ($request->filled($name)) {
                $conditions[] = $condition;
                $bindings[] = $value;
            }
        }

        if ($request->filled('piece_num')) {
            $conditions[] = 't.piece_num = ?';
            $bindings[] = $request->integer('piece_num');
        }

        if ($request->filled('query')) {
            $conditions[] = '(t.label_operation LIKE ? OR t.doc_ref LIKE ?)';
            $pattern = '%' . $this->startingWith($request->string('query')->toString());
            array_push($bindings, $pattern, $pattern);
        }

        return [implode(' AND ', $conditions), $bindings];
    }

    /**
     * Error result when the ledger table does not exist, which on Dolibarr
     * 23 and later means the Accounting module was never enabled.
     *
     * @throws SqlUnavailableException
     */
    protected function missingLedger(SqlGateway $sql): ?Response
    {
        $table = $sql->prefix() . 'accounting_bookkeeping';

        $rows = $sql->select(
            'SELECT COUNT(*) AS found FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table],
        );

        if ((int) ($rows[0]['found'] ?? 0) > 0) {
            return null;
        }

        return Response::error("The general ledger table {$table} does not exist in the Dolibarr database: the Accounting (double entry) module has never been enabled there, so there are no ledger entries to read.");
    }

    /**
     * LIKE pattern matching the values starting with the given text taken
     * literally.
     */
    protected function startingWith(string $value): string
    {
        return addcslashes($value, '\\%_') . '%';
    }

    /**
     * Amount column as a number rounded to the cent.
     */
    protected function amount(mixed $value): float
    {
        return round((float) $value, 2);
    }
}
