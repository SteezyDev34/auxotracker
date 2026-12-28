<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Tipster extends Model
{
    use HasFactory;

    /**
     * Les attributs qui sont assignables en masse.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'name',
        'link',
        'description',
        'is_active',
    ];

    /**
     * Les attributs qui doivent être castés.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'is_active' => 'boolean',
    ];

    /** Tout nouveau tipster suit le rattrapage progressif des pertes (LossRecoveryService). */
    protected static function booted(): void
    {
        static::creating(fn (Tipster $tipster) => $tipster->recovery_since ??= now()->toDateString());
    }

    /**
     * Relation avec l'utilisateur propriétaire du tipster.
     *
     * @return BelongsTo
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Nom comparable : sans casse, ni ®, ™, emoji ou espaces en trop. */
    public static function comparableName(string $name): string
    {
        $name = preg_replace('/[^\p{L}\p{M}\p{N}\p{P}\s]|\x{FE0F}|\x{200D}/u', '', $name);
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * Tipster de l'utilisateur, par ID ou par nom ("X" et "X ®️" sont le même).
     * Avec $create, un nom inconnu est créé et rattaché à cet utilisateur.
     */
    public static function resolveForUser(int $userId, $value, bool $create = false): ?self
    {
        $value = trim((string) $value);
        if ($value === '') return null;
        if (ctype_digit($value)) return self::where('user_id', $userId)->find((int) $value);

        $key = self::comparableName($value);
        if ($key === '') return null;
        $found = self::where('user_id', $userId)->orderBy('id')->get()
            ->first(fn ($t) => self::comparableName($t->name) === $key);
        if ($found || !$create) return $found;

        $name = trim(preg_replace('/\s+/u', ' ', preg_replace('/[®™©]\x{FE0F}?/u', '', $value)));
        return self::create(['user_id' => $userId, 'name' => mb_substr($name, 0, 255), 'is_active' => true]);
    }
}
