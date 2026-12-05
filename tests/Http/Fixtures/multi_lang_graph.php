<?php

declare(strict_types=1);

return [
    'graph_code' => 'multi-lang-flow',
    'graph_id' => 2001,
    'default_lang' => 'es',
    'allowed_langs' => ['es', 'en'],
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
        ['edge_id' => 10, 'lang' => 'en', 'text' => 'Continue with the demo'],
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
            'id' => 101,
            'node_id' => 1,
            'lang' => 'en',
            'title' => 'Welcome to ExecKernel',
            'subtitle' => 'Minimal demo',
            'description' => 'Choose an option to reach the terminal node.',
        ],
        [
            'id' => 200,
            'node_id' => 2,
            'lang' => 'es',
            'title' => 'Fin del flujo',
            'subtitle' => 'Nodo terminal',
            'description' => 'Aquí se devuelve un output final.',
        ],
        [
            'id' => 201,
            'node_id' => 2,
            'lang' => 'en',
            'title' => 'End of the flow',
            'subtitle' => 'Terminal node',
            'description' => 'A final output is returned here.',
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
        [
            'node_id' => 2,
            'type' => 'content',
            'label' => 'Final message',
            'content' => 'Thanks for trying the ExecKernel demo.',
            'lang' => 'en',
        ],
    ],
    'conditions' => [],
];
