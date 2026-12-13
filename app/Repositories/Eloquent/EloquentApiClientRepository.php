<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\ApiClient;
use App\Repositories\Contracts\ApiClientRepositoryInterface;

final readonly class EloquentApiClientRepository implements ApiClientRepositoryInterface
{
    public function __construct(
        private ApiClient $model,
    ) {}

    public function findActivePublicKeyHex(string $clientId): ?string
    {
        $key = $this->model->newQuery()->whereKey($clientId)->where('is_active', true)->value('public_key_hex');

        return is_string($key) ? $key : null;
    }
}
