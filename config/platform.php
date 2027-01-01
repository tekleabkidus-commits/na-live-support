<?php

declare(strict_types=1);

/* The platform as a product: which version it is, and the key its own files are signed with. */
return [
    /*
     * Goes up with every release that adds or changes a setting, a switch or a field of the look.
     * A configuration file says which version wrote it, and an older platform refuses a newer file
     * (Doc 16 EC-08), so this number is what makes that sentence true.
     */
    'version' => '1.16.0',

    /*
     * The key configuration files are signed with (Doc 16 FR-13, SEC-04). A test system and the live
     * system read each other's files only when both are given the same key here. Left empty, a key is
     * made from APP_KEY, and files are then good for this installation alone.
     */
    'file_key' => env('CONFIG_FILE_KEY'),
];
