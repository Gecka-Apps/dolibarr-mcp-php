<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Dolibarr\Sql\SelectGuard;

it('accepts a single SELECT', function (string $sql) {
    SelectGuard::assert($sql);

    expect(true)->toBeTrue();
})->with([
    'plain' => 'SELECT rowid, ref FROM llx_facture WHERE entity = ?',
    'lowercase with trailing semicolon' => "  select 1;\n",
    'parenthesised union' => '(SELECT 1) UNION (SELECT 2)',
    'semicolon in a string' => "SELECT * FROM llx_societe WHERE nom = 'A; DROP TABLE llx_user'",
    'keyword in a string' => "SELECT 'INSERT INTO x' AS label",
    'escaped quotes' => "SELECT 'it''s', 'it\\'s; ok', \"say \\\"hi\\\"\"",
    'quoted identifier' => 'SELECT `into` FROM `llx_c;odes`',
    'comments' => "SELECT 1 -- trailing ; comment\n, 2 # hash ; comment\n, 3 /* block ; DELETE */",
    'optimizer hint' => 'SELECT /*+ MAX_EXECUTION_TIME(1000) */ 1',
    'reference analytics query' => <<<'SQL'
        SELECT p.rowid AS id, p.ref, CAST(SUM(fd.qty) AS SIGNED) AS total_qty_sold
        FROM llx_facturedet fd
        JOIN llx_facture f ON fd.fk_facture = f.rowid
        JOIN llx_product p ON fd.fk_product = p.rowid
        WHERE f.fk_statut > 0 AND f.datef >= DATE_SUB(NOW(), INTERVAL ? MONTH)
        GROUP BY p.rowid
        ORDER BY total_qty_sold DESC
        LIMIT ?
        SQL,
]);

it('refuses anything else', function (string $sql, string $reason) {
    expect(fn() => SelectGuard::assert($sql))->toThrow(InvalidArgumentException::class, $reason);
})->with([
    'empty' => ['  ; ', 'empty'],
    'comment only' => ['-- nothing', 'empty'],
    'update' => ['UPDATE llx_user SET admin = 1', 'Only SELECT'],
    'delete' => ['DELETE FROM llx_facture', 'Only SELECT'],
    'cte' => ['WITH x AS (SELECT 1) SELECT * FROM x', 'Only SELECT'],
    'show' => ['SHOW TABLES', 'Only SELECT'],
    'second statement' => ['SELECT 1; DROP TABLE llx_user', 'single'],
    'two semicolons' => ['SELECT 1;;', 'single'],
    'statement after a comment' => ["SELECT 1 -- x\n; DELETE FROM llx_user", 'single'],
    'leading comment hiding nothing' => ['/* SELECT */ DELETE FROM llx_user', 'Only SELECT'],
    'into outfile' => ["SELECT * FROM llx_user INTO OUTFILE '/tmp/u'", 'INTO'],
    'into variable' => ['SELECT pass_crypted INTO @p FROM llx_user', 'INTO'],
    'for update' => ['SELECT * FROM llx_facture FOR UPDATE', 'FOR UPDATE'],
    'lock in share mode' => ['SELECT * FROM llx_facture LOCK IN SHARE MODE', 'LOCK IN SHARE MODE'],
    'executable comment' => ['SELECT 1 /*! ; DROP TABLE llx_user */', 'Executable comments'],
    'mariadb executable comment' => ['SELECT 1 /*M!100100 , 2 */', 'Executable comments'],
    'unterminated string' => ["SELECT 'abc", 'unterminated'],
    'unterminated comment' => ['SELECT 1 /* abc', 'unterminated'],
    'backslash closing nothing' => ["SELECT 'abc\\'", 'unterminated'],
]);
