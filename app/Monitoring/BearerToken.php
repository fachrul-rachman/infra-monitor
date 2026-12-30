<?php

namespace App\Monitoring;

final class BearerToken
{
    public const int MAX_LENGTH = 4096;

    // Some providers use opaque tokens with separators such as Sanctum's "|".
    // Accept visible ASCII only so a token cannot introduce another header line.
    public const string PATTERN = '~\A[\x21-\x7e]+\z~';
}
