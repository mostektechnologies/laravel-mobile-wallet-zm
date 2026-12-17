<?php

arch('payment code contains no debug calls', function () {
    expect('Mak8Tech\\MobileWalletZm')->not->toUse(['dd', 'dump', 'ray']);
});
