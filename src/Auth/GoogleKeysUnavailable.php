<?php

namespace App\Auth;

/** Les clés publiques de Google n'ont pas pu être lues : panne de notre côté, pas un jeton refusé. */
final class GoogleKeysUnavailable extends \RuntimeException
{
}
