<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Live\Support;

/**
 * Replaces the identifying values of a Dolibarr answer with synthetic ones,
 * keeping keys, types, formats and empty values, so the answer can be
 * committed as a test fixture.
 *
 * A value is replaced when its key names something identifying (names,
 * contact details, phone numbers, birth dates, references, notes, URLs,
 * extra fields), when it is an amount, or when it is text the allowlist
 * does not know. Identifiers, status codes, flags, rates, quantities and
 * the other timestamps are kept. A reference that repeats the id of its
 * object (contacts, events, users) is an identifier, and is kept too.
 *
 * Equal inputs give equal outputs within one instance, so a reference seen
 * in a list and in a detail answer stays the same. Amounts are derived from
 * a keyed hash with a random key, and cannot be traced back.
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
class FixtureAnonymizer
{
    /** Keys whose value is always replaced. */
    protected const string IDENTIFYING = '/^(name|nom|name_alias|firstname|lastname|civility.*|.*email.*|.*phone.*|.*fax.*|.*mobile.*|.*address.*|town|zip|url|.*_url|ref|ref_.*|.*_ref|note.*|description|desc|label|libelle|product_label|.*_desc|code_client|code_fournisseur|code_compta.*|accountancy_code.*|idprof\d|tva_intra|siren|siret|ape|barcode|last_main_doc|close_note|location_incoterms|ip|skype|twitter|facebook|linkedin|options_.*|import_key|title)$/';

    /** Keys of a date of birth, replaced by a synthetic date. */
    protected const string BIRTH = '/^(birth|birthday|dateofbirth|birth_date)$/';

    /** Keys of a numeric value that is an amount. */
    protected const string AMOUNT = '/(total|price|subprice|^pu_|_pu_|amount|paid|remain|pa_ht|stamp|capital|deposit|creditnote|budget|solde|balance|salary|^thm$|^tjm$)/';

    /** Synthetic date of birth: 1 January 1990, 12:00 UTC. */
    protected const int BIRTH_TIMESTAMP = 631195200;

    /** Keys whose text is a code or a label from a dictionary, kept as is. */
    protected const array KEEP_TEXT = [
        'module', 'element', 'table_element', 'multicurrency_code', 'country_code', 'model_pdf',
        'cond_reglement_code', 'cond_reglement_doc', 'mode_reglement_code', 'status_prospect_label',
        'vat_src_code', 'default_lang', 'currency_code', 'state_code', 'type_code', 'code', 'source',
    ];

    /** @var array<string, string> Synthetic text per original value. */
    protected array $texts = [];

    /** @var array<string, int> Counter per key. */
    protected array $counters = [];

    /** @var list<string> Original values that were replaced. */
    protected array $replaced = [];

    /** @var array<string, true> Values kept as they were, codes of KEEP_TEXT aside. */
    protected array $kept = [];

    protected string $secret;

    /**
     * Create an anonymizer with a fresh hashing key.
     */
    public function __construct()
    {
        $this->secret = random_bytes(32);
    }

    /**
     * Anonymize a decoded answer.
     */
    public function anonymize(mixed $data, string $key = ''): mixed
    {
        if (is_array($data)) {
            $result = [];

            foreach ($data as $childKey => $value) {
                $result[$childKey] = $childKey === 'ref' && $this->repeatsId($data)
                    ? $this->keep('ref', $value)
                    : $this->anonymize($value, is_string($childKey) ? $childKey : $key);
            }

            return $result;
        }

        if ($data === null || $data === '' || is_bool($data)) {
            return $data;
        }

        $replacement = $this->replacement($key, $data);

        if ($replacement !== $data) {
            $this->replaced[] = (string) $data;

            return $replacement;
        }

        return $this->keep($key, $data);
    }

    /**
     * Original values that were replaced, to check that none of them
     * remains anywhere.
     *
     * @return list<string>
     */
    public function replaced(): array
    {
        return array_values(array_unique($this->replaced));
    }

    /**
     * Replaced values of three characters or more that another field still
     * carries as it was: an amount repeated under a key the anonymizer
     * does not know, for instance.
     *
     * Only kept values are searched: a synthetic text holds the name of its
     * key, and keys are property names, not data. The codes of KEEP_TEXT
     * are left out, being dictionary words rather than data.
     *
     * @return list<string>
     */
    public function survivors(): array
    {
        return array_values(array_filter(
            $this->replaced(),
            fn(string $original): bool => mb_strlen($original) >= 3 && isset($this->kept[$original]),
        ));
    }

    /**
     * A value kept as it was, recorded for the survivor check.
     */
    protected function keep(string $key, mixed $value): mixed
    {
        if (is_scalar($value) && ! is_bool($value) && $value !== '' && ! in_array($key, self::KEEP_TEXT, true)) {
            $this->kept[(string) $value] = true;
        }

        return $value;
    }

    /**
     * Whether the reference of an object is its own id.
     *
     * @param  array<mixed>  $object
     */
    protected function repeatsId(array $object): bool
    {
        return isset($object['ref'], $object['id'])
            && is_scalar($object['ref'])
            && is_scalar($object['id'])
            && (string) $object['ref'] === (string) $object['id'];
    }

    /**
     * Synthetic value for a scalar under a key, or the value itself when
     * it is kept.
     */
    protected function replacement(string $key, mixed $value): mixed
    {
        $numeric = is_int($value) || is_float($value) || (is_string($value) && is_numeric($value));

        if (preg_match(self::BIRTH, $key) === 1) {
            return $this->birth($key, $value);
        }

        if (preg_match(self::IDENTIFYING, $key) === 1) {
            return is_string($value) ? $this->text($key, $value) : $this->amount($value);
        }

        if ($numeric && preg_match(self::AMOUNT, $key) === 1) {
            return $this->amount($value);
        }

        if (is_string($value) && ! $numeric && ! in_array($key, self::KEEP_TEXT, true)) {
            return $this->text($key, $value);
        }

        return $value;
    }

    /**
     * Synthetic date of birth in the form of the original: a timestamp as
     * an integer or a string of digits, or a YYYY-MM-DD date.
     */
    protected function birth(string $key, int|float|string $value): int|string
    {
        return match (true) {
            is_int($value), is_float($value) => self::BIRTH_TIMESTAMP,
            preg_match('/^-?\d+$/', $value) === 1 => (string) self::BIRTH_TIMESTAMP,
            preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 => '1990-01-01' . substr($value, 10),
            default => $this->text($key, $value),
        };
    }

    /**
     * Synthetic text shaped after its key, the same for the same original.
     */
    protected function text(string $key, string $value): string
    {
        $memo = "{$key}\0{$value}";

        if (isset($this->texts[$memo])) {
            return $this->texts[$memo];
        }

        $n = $this->counters[$key] = ($this->counters[$key] ?? 0) + 1;

        return $this->texts[$memo] = match (true) {
            str_contains($key, 'email') => "contact{$n}@example.test",
            str_ends_with($key, 'url') => "https://erp.example.test/{$key}/{$n}",
            (bool) preg_match('/phone|fax|mobile/', $key) => sprintf('+687%06d', $n),
            $key === 'zip' => sprintf('98%03d', $n),
            $key === 'last_main_doc' => "facture/DOC-{$n}/DOC-{$n}.pdf",
            (bool) preg_match('/^(ref|ref_.*|.*_ref|code_.*|idprof\d|tva_intra|barcode)$/', $key) => sprintf('%s-%04d', strtoupper($key), $n),
            default => ucfirst(str_replace('_', ' ', $key)) . " {$n}",
        };
    }

    /**
     * Synthetic amount with the sign, type and number of decimals of the
     * original, the same for the same original. Zero stays zero.
     */
    protected function amount(int|float|string $value): int|float|string
    {
        if ((float) $value == 0.0) {
            return $value;
        }

        $hash = (int) hexdec(substr(hash_hmac('sha256', (string) $value, $this->secret), 0, 8));
        $magnitude = ($hash % 1_000_000) / 100;
        $negative = (float) $value < 0;

        if (is_int($value)) {
            return (int) $magnitude * ($negative ? -1 : 1);
        }

        if (is_float($value)) {
            return $negative ? -$magnitude : $magnitude;
        }

        $decimals = str_contains($value, '.') ? strlen(substr($value, strpos($value, '.') + 1)) : 0;

        return ($negative ? '-' : '') . number_format($magnitude, $decimals, '.', '');
    }
}
