<?php

namespace App\Jobs;

/** То же, что UpdateTariffJob, но при подключении: в журнале видно отдельно. */
class ConnectionJob extends UpdateTariffJob
{
    protected const ACTION = 'connection_update_tariff';
}
