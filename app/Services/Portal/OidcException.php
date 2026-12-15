<?php

namespace App\Services\Portal;

use RuntimeException;

/**
 * Вход через портал не удался: токен не прошёл проверку или портал недоступен.
 */
final class OidcException extends RuntimeException {}
