<?php

namespace App\Auth;

/** Jeton Google illisible, expiré, destiné à une autre application ou sans e-mail vérifié. */
final class InvalidGoogleToken extends \RuntimeException
{
}
