<?php

return [

    /*
    | The print agent's source, zipped for download from the counter and for the
    | agents' own updater. The deploy kit copies it next to the backend as
    | agent-package/; in development it is the repository's agent/ folder.
    */
    'package_dir' => env('AGENT_PACKAGE_DIR', is_dir(base_path('agent-package')) ? base_path('agent-package') : base_path('../agent')),

];
