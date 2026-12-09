<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Models;

use App\Enums\ToolCategory;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * Local record of a Dolibarr user, carrying the permissions granted on the
 * MCP server. Identity and business rights stay in Dolibarr.
 *
 * @property int $id
 * @property int $dolibarr_id
 * @property string $login
 * @property string|null $name
 * @property string|null $email
 * @property string|null $api_key
 * @property string|null $api_key_hash
 * @property bool $is_admin
 * @property bool $can_use
 * @property bool $can_write
 * @property bool $can_delete
 * @property bool $can_sql
 * @property bool $can_accounting
 * @property Carbon|null $last_seen_at
 *
 * @author Laurent Dinclaux <laurent@gecka.nc>
 * @copyright Gecka <contact@gecka.nc>
 * @license AGPL-3.0-or-later
 */
#[Fillable(['dolibarr_id', 'login', 'name', 'email', 'api_key', 'is_admin', 'can_use', 'can_write', 'can_delete', 'can_sql', 'can_accounting', 'last_seen_at'])]
#[Hidden(['api_key', 'api_key_hash', 'remember_token'])]
class User extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    /**
     * Same defaults as the table, so a model that was not read back from
     * the database still answers permission checks.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_admin' => false,
        'can_use' => false,
        'can_write' => false,
        'can_delete' => false,
        'can_sql' => false,
        'can_accounting' => false,
    ];

    /**
     * Hash under which an API key is indexed, so a presented key can be
     * matched without decrypting every stored one.
     */
    public static function hashApiKey(string $apiKey): string
    {
        return hash('sha256', $apiKey);
    }

    /**
     * Whether the user may see and call tools of the given category.
     *
     * This only covers what the MCP server grants. The Dolibarr right a
     * tool requires is checked separately.
     */
    public function allows(ToolCategory $category): bool
    {
        if (! $this->can_use) {
            return false;
        }

        return match ($category) {
            ToolCategory::Read => true,
            ToolCategory::Write => $this->can_write,
            ToolCategory::Delete => $this->can_delete,
            ToolCategory::Sql => $this->can_sql,
            ToolCategory::Accounting => $this->can_accounting,
        };
    }

    /**
     * Keep the lookup hash in step with the stored key.
     */
    protected static function booted(): void
    {
        static::saving(function (User $user): void {
            if ($user->isDirty('api_key')) {
                $user->api_key_hash = $user->api_key === null ? null : self::hashApiKey($user->api_key);
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'is_admin' => 'boolean',
            'can_use' => 'boolean',
            'can_write' => 'boolean',
            'can_delete' => 'boolean',
            'can_sql' => 'boolean',
            'can_accounting' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }
}
