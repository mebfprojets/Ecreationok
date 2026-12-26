<?php

namespace App\Exceptions;

/** essai:parcours : SQL Server a annulé la transaction d'essai ; continuer écrirait réellement en base. */
class TransactionPerdueException extends \RuntimeException
{
}
