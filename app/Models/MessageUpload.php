<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use App\Support\Tenancy\TenantScoped;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A file an agent added to a reply, scanned and clean (ADR 0083). Written only by
 * App\Domain\Conversations\Files; `created_at` is the database's.
 *
 * @property string $conversation_id
 * @property string $user_id
 * @property string $client_key
 * @property string $storage_key
 * @property string $kind
 * @property string $mime
 * @property int $bytes
 * @property int|null $width
 * @property int|null $height
 * @property string $file_name
 * @property \Carbon\CarbonImmutable|null $used_at
 * @property \Carbon\CarbonImmutable|null $removed_at
 */
#[Fillable(['id', 'conversation_id', 'user_id', 'client_key', 'storage_key', 'kind', 'mime', 'bytes', 'width', 'height', 'file_name'])]
final class MessageUpload extends Model implements TenantScoped
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'message_uploads';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['bytes' => 'integer', 'width' => 'integer', 'height' => 'integer', 'used_at' => 'immutable_datetime', 'removed_at' => 'immutable_datetime'];
    }

    /** The primary key as the string it always is (C-01). */
    public function identifier(): string
    {
        $key = $this->getKey();

        return is_string($key) && $key !== '' ? $key : throw new LogicException('MessageUpload has no string primary key (C-01).');
    }
}
