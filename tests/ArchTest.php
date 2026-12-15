<?php

declare(strict_types=1);

arch('source files use strict types')
    ->expect('AlexanderPoellmann\\LaravelPostPlc')
    ->toUseStrictTypes();

arch('production code has no debugging helpers')
    ->expect('AlexanderPoellmann\\LaravelPostPlc')
    ->not->toUse(['dd', 'dump', 'ray']);

arch('only the SFTP connection of the tracking feed uses the optional phpseclib')
    ->expect('phpseclib3')
    ->toOnlyBeUsedIn('AlexanderPoellmann\\LaravelPostPlc\\Tracking\\Feed\\PhpseclibSftpConnection');
