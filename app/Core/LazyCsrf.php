<?php

declare(strict_types=1);

namespace App\Core;

/**
 * The CSRF token, made only when a template prints it (1.4.3, BH-DEC-10).
 *
 * The single-item controllers pass `$csrf` to themes. Building the token
 * eagerly started a session for every anonymous visitor of every post, page
 * and content-type item, sending Set-Cookie and Cache-Control: no-store, so
 * page caches skipped those pages and crawlers filled the session folder.
 * Most themes never print it (bh_comment_form() fetches its own token
 * before posting); a theme that does still gets the token, because printing
 * this object (`<?= $csrf ?>`, htmlspecialchars($csrf), "…$csrf…") calls
 * __toString(), which starts the session then.
 */
final class LazyCsrf implements \Stringable, \JsonSerializable
{
    private ?string $token = null;

    public function __toString(): string
    {
        return $this->token ??= Application::getInstance()->make(Session::class)->csrfToken();
    }

    public function jsonSerialize(): string
    {
        return $this->__toString();
    }
}
