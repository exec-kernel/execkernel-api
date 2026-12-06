<?php

declare(strict_types=1);

$graph = json_decode(file_get_contents(__DIR__ . '/demo.json'), true, 512, JSON_THROW_ON_ERROR);

return [
    'graph_code' => $graph['graph_code'],
    'graph_id' => $graph['graph_id'],
    'default_lang' => $graph['default_lang'],
    'allowed_langs' => $graph['allowed_langs'],
    'initial_context' => [
        'user_name' => 'Ejemplo',
        'channel' => 'demo',
    ],
    'graph' => $graph,
    'edge_to_choose' => 10,
];
