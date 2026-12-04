<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomField extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'label',
        'description',
        'type',
        'options',
        'default_value',
        'is_public',
        'is_required',
        'is_static',
        'scope',
        'contact_list_id',
        'sort_order',
        'user_id',
    ];

    protected $casts = [
        'options' => 'array',
        'is_public' => 'boolean',
        'is_required' => 'boolean',
        'is_static' => 'boolean',
    ];

    /**
     * Reserved field names that cannot be used for custom fields
     */
    public const RESERVED_NAMES = [
        'email', 'first_name', 'last_name', 'phone', 'device',
        'ip_address', 'user_agent', 'subscribed_at', 'confirmed_at',
        'last_opened_at', 'last_clicked_at', 'opens_count', 'clicks_count',
        'source', 'tags', 'status', 'id', 'created_at', 'updated_at',
        'unsubscribe_link', 'unsubscribe_url', 'activate', 'unsubscribe', 'unsubscribe_now',
    ];

    /**
     * Get the user who owns this field
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the contact list this field belongs to (for list-specific fields)
     */
    public function contactList(): BelongsTo
    {
        return $this->belongsTo(ContactList::class);
    }

    /**
     * Get all values for this field across subscribers
     */
    public function values(): HasMany
    {
        return $this->hasMany(SubscriberFieldValue::class);
    }

    /**
     * Scope: Only global fields
     */
    public function scopeGlobal($query)
    {
        return $query->where('scope', 'global');
    }

    /**
     * Scope: Only list-specific fields
     */
    public function scopeForList($query, int $listId)
    {
        return $query->where(function ($q) use ($listId) {
            $q->where('scope', 'global')
              ->orWhere(function ($q2) use ($listId) {
                  $q2->where('scope', 'list')
                     ->where('contact_list_id', $listId);
              });
        });
    }

    /**
     * Scope: Only public fields (visible in forms)
     */
    public function scopePublic($query)
    {
        return $query->where('is_public', true);
    }

    /**
     * Scope: fields this account may use — its own and the shared ones
     * without an owner. Never another account's fields.
     */
    public function scopeUsableBy($query, ?int $userId)
    {
        return $query->where(function ($q) use ($userId) {
            $q->whereNull('user_id');
            if ($userId !== null) {
                $q->orWhere('user_id', $userId);
            }
        });
    }

    /**
     * The numeric id of a custom field as a subscription form names it:
     * "custom_<id>", or the bare id that older embeds post.
     */
    public static function idFromFormKey(mixed $key): ?int
    {
        if (is_int($key)) {
            return $key > 0 ? $key : null;
        }

        if (is_string($key) && preg_match('/^(?:custom_)?([1-9][0-9]*)$/', $key, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * The non-empty options of a select, radio or checkbox field, in order.
     */
    public function choiceOptions(): array
    {
        if (!in_array($this->type, ['select', 'radio', 'checkbox'], true)) {
            return [];
        }

        $options = [];
        foreach ((array) ($this->options ?? []) as $option) {
            if (!is_scalar($option)) {
                continue;
            }
            $option = trim((string) $option);
            if ($option !== '' && !in_array($option, $options, true)) {
                $options[] = $option;
            }
        }

        return $options;
    }

    /**
     * A checkbox without options is a single yes/no box, e.g. a consent.
     */
    public function isSingleCheckbox(): bool
    {
        return $this->type === 'checkbox' && $this->choiceOptions() === [];
    }

    /**
     * Get the placeholder syntax for this field
     */
    public function getPlaceholderAttribute(): string
    {
        return '[[' . $this->name . ']]';
    }

    /**
     * Check if a field name is reserved
     */
    public static function isReservedName(string $name): bool
    {
        return in_array(strtolower($name), array_map('strtolower', self::RESERVED_NAMES));
    }

    /**
     * Validate field name format (only alphanumeric and underscore)
     */
    public static function isValidName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_]*$/i', $name) === 1;
    }
}
