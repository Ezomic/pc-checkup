<?php

declare(strict_types=1);

return [

    /*
    | The owner's self-hosted RustDesk server, filled into the Windows installer
    | when it is downloaded. Leave unset and the installer is not offered.
    */

    'host' => env('RUSTDESK_HOST'),

    'relay' => env('RUSTDESK_RELAY'),

    'key' => env('RUSTDESK_KEY'),

    /*
    | The RustDesk release the installer downloads, and the SHA-256 of its
    | rustdesk-<version>-x86_64.exe. The script refuses to run a file that does
    | not match, so a new upstream release reaches customer PCs only after it
    | was tested and pinned here. To bump: test the release, then copy the
    | asset's digest from
    | gh api repos/rustdesk/rustdesk/releases/tags/<version> --jq '.assets[] | select(.name | endswith("x86_64.exe")) | .digest'
    */

    'version' => '1.5.3',

    'sha256' => '523ba0efbf62a21739961b62c7daaffb44d3da86139c546b364fd4e1333ed249',

    'link_minutes' => 60,

];
