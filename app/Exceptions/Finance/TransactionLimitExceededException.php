<?php

declare(strict_types=1);

namespace App\Exceptions\Finance;

use DomainException;

final class TransactionLimitExceededException extends DomainException {}
