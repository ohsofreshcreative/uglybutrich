<?php

namespace App\Ubr\Infrastructure\OnOrbit;

use RuntimeException;

/**
 * Błąd OnOrbit z rodzajem decydującym o obsłudze:
 * - AUTH → token nieważny / wygasły / odwołany albo bez wymaganego zakresu: połączenie wymaga nowego tokenu (bez ponowień),
 * - FORBIDDEN / NOT_FOUND / INVALID / CONFLICT → trwałe (bez ponowień, komunikat dla użytkownika),
 * - RATE_LIMITED / SERVER / NETWORK → tymczasowe (ponowienie z backoffem / Retry-After, z limitem prób).
 *
 * W odróżnieniu od ClickUp nie ma stanu „niejednoznaczny”: POST /tasks idzie z Idempotency-Key, więc ponowienie
 * po timeoucie lub 5xx zwraca zapamiętaną odpowiedź zamiast tworzyć drugie zadanie (okno klucza: 24 h).
 */
final class OnOrbitError extends RuntimeException
{
	public const AUTH = 'auth';

	public const FORBIDDEN = 'forbidden';

	public const NOT_FOUND = 'not_found';

	public const CONFLICT = 'conflict';

	public const RATE_LIMITED = 'rate_limited';

	public const SERVER = 'server';

	public const NETWORK = 'network';

	public const INVALID = 'invalid';

	public const CONFIG = 'config';

	public function __construct(
		public readonly string $kind,
		string $message,
		public readonly ?int $httpStatus = null,
		public readonly string $apiCode = '',
		public readonly int $retryAfter = 0,
	) {
		parent::__construct($message);
	}

	public function temporary(): bool
	{
		return in_array($this->kind, [self::RATE_LIMITED, self::SERVER, self::NETWORK], true)
			// Równoległe żądanie z tym samym kluczem idempotencji jeszcze trwa — krótko poczekać.
			|| ($this->kind === self::CONFLICT && $this->apiCode === 'idempotency_in_progress');
	}

	public function needsReconnect(): bool
	{
		return $this->kind === self::AUTH;
	}
}
