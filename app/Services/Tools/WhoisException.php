<?php

namespace App\Services\Tools;

/** A WHOIS / RDAP lookup that couldn't be done, with a message meant for the operator. */
class WhoisException extends \RuntimeException {}
