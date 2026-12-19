<?php

namespace App\Models\Concerns;

use App\Support\ProtocolNumber;

/**
 * Gives the model a short protocol number per condominium (#35).
 *
 * The using class defines protocolKind() (ProtocolNumber::OCCURRENCE or
 * ::RESERVATION). The number is taken when the row is created and is
 * not mass assignable.
 */
trait HasProtocolNumber
{
    abstract public static function protocolKind(): string;

    protected static function bootHasProtocolNumber(): void
    {
        static::creating(function (self $model) {
            // Always from the counter: a number set by the caller would not
            // advance it and a later creation would collide.
            $model->number = ProtocolNumber::next($model->condominium_id, static::protocolKind());
        });
    }

    /**
     * "OC-42" / "RS-17".
     */
    public function getProtocolAttribute(): ?string
    {
        return $this->number ? ProtocolNumber::format(static::protocolKind(), $this->number) : null;
    }
}
