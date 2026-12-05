<?php

declare(strict_types=1);

return [
    'graph_code' => 'demo-flow',
    'graph_id' => 1001,
    'default_lang' => 'es',
    'allowed_langs' => ['es'],
    'initial_context' => [
        'user_name' => 'Ejemplo',
        'channel' => 'demo',
    ],
    'graph' => [
        'graph_code' => 'demo-flow',
        'graph_id' => 1001,
        'default_lang' => 'es',
        'allowed_langs' => ['es'],
        'root_node_id' => 1,
        'nodes' => [
            ['id' => 1, 'is_terminal' => false],
            ['id' => 2, 'is_terminal' => true],
        ],
        'edges' => [
            ['id' => 10, 'from' => 1, 'to' => 2],
        ],
        'labels' => [
            ['edge_id' => 10, 'lang' => 'es', 'text' => 'Continuar con la demo'],
        ],
        'metadata' => [
            [
                'id' => 100,
                'node_id' => 1,
                'lang' => 'es',
                'title' => 'Bienvenido a ExecKernel',
                'subtitle' => 'Demo mínima',
                'description' => 'Elige una opción para avanzar al nodo terminal.',
            ],
            [
                'id' => 200,
                'node_id' => 2,
                'lang' => 'es',
                'title' => 'Fin del flujo',
                'subtitle' => 'Nodo terminal',
                'description' => 'Aquí se devuelve un output final.',
            ],
        ],
        'outputs' => [
            [
                'node_id' => 2,
                'type' => 'content',
                'label' => 'Mensaje final',
                'content' => 'Gracias por probar la demo de ExecKernel.',
                'lang' => 'es',
            ],
        ],
        'conditions' => [],
    ],
    'edge_to_choose' => 10,
];
