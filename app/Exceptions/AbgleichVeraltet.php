<?php

namespace App\Exceptions;

/**
 * Zwischen Vorschau und Bestätigung haben sich Daten geändert: Der Import würde
 * etwas anderes tun (vor allem löschen), als angezeigt war. Es ist nichts
 * geschrieben; die Änderungen müssen neu angezeigt und bestätigt werden.
 */
class AbgleichVeraltet extends \RuntimeException
{
}
