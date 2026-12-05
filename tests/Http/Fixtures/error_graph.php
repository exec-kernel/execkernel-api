<?php

declare(strict_types=1);

return [
    'graph_code' => 'error-flow',
    'graph_id' => 2001,
    'default_lang' => 'es',
    'allowed_langs' => ['es'],
    'root_node_id' => 1,
    'nodes' => [
        ['id' => 1, 'is_terminal' => false],
        ['id' => 2, 'is_terminal' => false],
        ['id' => 3, 'is_terminal' => false],
        ['id' => 4, 'is_terminal' => true],
    ],
    'edges' => [
        ['id' => 10, 'from' => 1, 'to' => 2],
        ['id' => 20, 'from' => 2, 'to' => 3],
        ['id' => 21, 'from' => 3, 'to' => 2],
        ['id' => 22, 'from' => 3, 'to' => 4],
        ['id' => 30, 'from' => 1, 'to' => 4],
    ],
    'labels' => [
        ['edge_id' => 10, 'lang' => 'es', 'text' => 'Entrar al ciclo'],
        ['edge_id' => 20, 'lang' => 'es', 'text' => 'Avanzar al nodo de vuelta'],
        ['edge_id' => 21, 'lang' => 'es', 'text' => 'Regresar al ciclo'],
        ['edge_id' => 22, 'lang' => 'es', 'text' => 'Salir al nodo final'],
        ['edge_id' => 30, 'lang' => 'es', 'text' => 'Continuar con validación'],
    ],
    'metadata' => [
        [
            'id' => 101,
            'node_id' => 1,
            'lang' => 'es',
            'title' => 'Nodo de validación',
            'subtitle' => 'Pruebas de error',
            'description' => 'Selecciona un edge para validar errores.',
        ],
        [
            'id' => 202,
            'node_id' => 2,
            'lang' => 'es',
            'title' => 'Nodo intermedio',
            'subtitle' => 'Reuso de edge',
            'description' => 'Avanza para preparar el reuso de edge.',
        ],
        [
            'id' => 303,
            'node_id' => 3,
            'lang' => 'es',
            'title' => 'Nodo de retorno',
            'subtitle' => 'Ciclo activo',
            'description' => 'Regresa al nodo anterior para reusar el edge.',
        ],
        [
            'id' => 404,
            'node_id' => 4,
            'lang' => 'es',
            'title' => 'Nodo final',
            'subtitle' => 'Destino bloqueado',
            'description' => 'Llegaste al final del flujo de prueba.',
        ],
    ],
    'outputs' => [
        [
            'node_id' => 4,
            'type' => 'content',
            'label' => 'Salida final',
            'content' => 'Salida de prueba para errores.',
            'lang' => 'es',
        ],
    ],
    'conditions' => [
        [
            'edge_id' => 30,
            'rule' => 'context_value',
            'params' => [
                'key' => 'allow',
                'operator' => '==',
                'value' => true,
            ],
        ],
    ],
];
