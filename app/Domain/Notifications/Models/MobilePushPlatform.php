<?php

namespace App\Domain\Notifications\Models;

enum MobilePushPlatform: string
{
    case Ios = 'ios';
    case Android = 'android';
}
