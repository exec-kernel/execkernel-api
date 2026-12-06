<?php

declare(strict_types=1);

namespace ExecKernelApi\Tests\Infrastructure\Graph;

use ExecKernel\Infrastructure\Engine\ExecKernelFactory;
use ExecKernel\Infrastructure\Loader\ArrayGraphLoader;
use ExecKernelApi\Application\Dto\NextRequest;
use ExecKernelApi\Application\Dto\ResumeRequest;
use ExecKernelApi\Application\Dto\StartRequest;
use ExecKernelApi\Application\Services\ExecKernelSessionService;
use ExecKernelApi\Infrastructure\Deployment\SqliteDatabase;
use ExecKernelApi\Infrastructure\Graph\GraphCatalogLoader;
use ExecKernelApi\Infrastructure\Session\PdoSessionStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DemoGraphLocalizationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ek-demo-language-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public static function graphs(): iterable
    {
        yield 'minimal' => ['demo', [10], 'Welcome to ExecKernel', 'Bienvenido a ExecKernel',
            'Thank you for trying the ExecKernel demo.', 'Gracias por probar la demo de ExecKernel.'];
        yield 'complex guided' => ['complex-demo', [110, 210, 410, 710, 1010], 'Start of the flow', 'Inicio del flujo',
            'You have completed the complex flow, which contains 12 nodes and offers multiple paths.',
            'Has completado el flujo complejo, que contiene 12 nodos y ofrece varias rutas.'];
        yield 'complex fast' => ['complex-demo', [120, 320, 620, 910, 1110], 'Start of the flow', 'Inicio del flujo',
            'You have completed the complex flow, which contains 12 nodes and offers multiple paths.',
            'Has completado el flujo complejo, que contiene 12 nodos y ofrece varias rutas.'];
    }

    public function testPhpExampleSharesCanonicalGraph(): void
    {
        $dir = dirname(__DIR__, 3) . '/resources/graphs';
        $json = json_decode(file_get_contents($dir . '/demo.json'), true, 512, JSON_THROW_ON_ERROR);
        $php = require $dir . '/demo.php';
        self::assertSame($json, $php['graph']);
        foreach (['graph_code', 'graph_id', 'default_lang', 'allowed_langs'] as $key) {
            self::assertSame($json[$key], $php[$key]);
        }
        self::assertSame('en', $php['default_lang']);
        self::assertSame(['en', 'es'], $php['allowed_langs']);
    }

    #[DataProvider('graphs')]
    public function testDefaultEnglishAndExistingSpanishSessions(string $file, array $path, string $enTitle, string $esTitle, string $enOutput, string $esOutput): void
    {
        $root = dirname(__DIR__, 3);
        $dir = $root . '/resources/graphs';
        $payload = json_decode(file_get_contents($dir . '/' . $file . '.json'), true, 512, JSON_THROW_ON_ERROR);
        $code = $payload['graph_code'];
        self::assertSame('en', $payload['default_lang']);
        self::assertSame(['en', 'es'], $payload['allowed_langs']);

        // Recreate the prior Spanish-only presentation without changing the
        // graph identity or topology, including the previous terminal copy.
        $legacy = $payload;
        $legacy['default_lang'] = 'es';
        $legacy['allowed_langs'] = ['es'];
        foreach (['labels', 'metadata', 'outputs'] as $field) {
            $legacy[$field] = array_values(array_filter($legacy[$field], static fn (array $row): bool => $row['lang'] === 'es'));
            self::assertCount(count($legacy[$field]) * 2, $payload[$field]);
        }
        if ($file === 'complex-demo') {
            $legacy['outputs'][0]['content'] = 'Se han recorrido más de 12 nodos con múltiples rutas de salida.';
        }

        $database = $this->directory . '/sessions.sqlite';
        $pdo = SqliteDatabase::connect($database);
        SqliteDatabase::migrate($pdo, $root . '/database/migrations');
        $store = new PdoSessionStore($pdo);
        $old = new ExecKernelSessionService((new ExecKernelFactory())->build(), new ArrayGraphLoader($legacy), $store);
        $active = $old->start(new StartRequest($code, null, ['marker' => 1.0]));
        $terminal = $old->start(new StartRequest($code));
        foreach ($path as $edge) {
            $terminal = $old->next(new NextRequest($terminal->sessionId, $edge));
        }
        self::assertSame($esTitle, $active->payload['title']);
        self::assertSame('es', $store->load($active->sessionId)->lang);
        self::assertSame('es', $store->load($terminal->sessionId)->lang);
        unset($old, $store, $pdo);

        // Reopen the same real SQLite database with the current catalogue.
        $pdo = SqliteDatabase::connect($database);
        SqliteDatabase::assertReady($pdo, $root . '/database/migrations');
        $store = new PdoSessionStore($pdo);
        $loader = new GraphCatalogLoader($dir);
        $loader->validateAll();
        $service = new ExecKernelSessionService((new ExecKernelFactory())->build(), $loader, $store);
        $resumed = $service->resume(new ResumeRequest($active->sessionId));
        self::assertSame($active->state, $resumed->state);
        self::assertSame($active->payload, $resumed->payload);
        $resumed = $service->resume(new ResumeRequest($terminal->sessionId));
        self::assertSame($terminal->state, $resumed->state);
        self::assertSame($esOutput, $resumed->payload['outputs'][0]['content']);
        self::assertSame('es', $resumed->payload['outputs'][0]['lang']);

        foreach ($path as $edge) {
            $resumed = $service->next(new NextRequest($active->sessionId, $edge));
        }
        self::assertSame($path, $resumed->state['history']['edges']);
        self::assertSame($esOutput, $resumed->payload['outputs'][0]['content']);
        self::assertSame('es', $store->load($active->sessionId)->lang);

        foreach ([null, 'en', 'es'] as $requested) {
            $lang = $requested ?? 'en';
            $fresh = $service->start(new StartRequest($code, $requested));
            self::assertSame($lang, $store->load($fresh->sessionId)->lang);
            self::assertSame($lang === 'en' ? $enTitle : $esTitle, $fresh->payload['title']);
            foreach ($path as $edge) {
                $fresh = $service->next(new NextRequest($fresh->sessionId, $edge));
            }
            self::assertSame($path, $fresh->state['history']['edges']);
            self::assertCount(1, $fresh->payload['outputs']);
            self::assertSame($lang, $fresh->payload['outputs'][0]['lang']);
            self::assertSame($lang === 'en' ? $enOutput : $esOutput, $fresh->payload['outputs'][0]['content']);
            $readback = $service->resume(new ResumeRequest($fresh->sessionId));
            self::assertSame($fresh->state, $readback->state);
            self::assertSame($fresh->payload, $readback->payload);
        }
    }
}
