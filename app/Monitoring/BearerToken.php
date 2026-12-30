<?php

namespace App\Monitoring;

final class BearerToken
{
    public const int MAX_LENGTH = 4096;

    // RFC 6750 bearer credentials contain no whitespace or control characters.
    public const string PATTERN = '~\A[A-Za-z0-9._+/\~-]+=*\z~';
}
