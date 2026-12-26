<?php

namespace App\Services;

use RuntimeException;

class IdempotencyConflictException extends RuntimeException {}
