<?php

declare(strict_types=1);

namespace App\Formulaire\Sync;

/** Ce qui a bougé depuis la dernière synchro avec le parent. */
enum SyncStatus: string
{
    /** Changé par le parent seulement : peut être reporté. */
    case Upstream = 'upstream';
    /** Changé des deux côtés, différemment : à trancher. */
    case Conflict = 'conflict';
    /** Changé ici seulement : affiché pour information. */
    case Local = 'local';
}
