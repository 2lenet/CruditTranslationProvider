<?php

declare(strict_types=1);

namespace Lle\CruditTranslationProvider\Tests\Integration;

use Lle\CruditTranslationProvider\Provider\CruditProviderFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Translation\Command\TranslationPullCommand;
use Symfony\Component\Translation\Command\TranslationPushCommand;
use Symfony\Component\Translation\Dumper\XliffFileDumper;
use Symfony\Component\Translation\Exception\ProviderException;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Provider\Dsn;
use Symfony\Component\Translation\Provider\FilteringProvider;
use Symfony\Component\Translation\Provider\TranslationProviderCollection;
use Symfony\Component\Translation\Reader\TranslationReader;
use Symfony\Component\Translation\Writer\TranslationWriter;

/**
 * Runs the real translation:pull and translation:push commands of Symfony, with the provider
 * of the bundle, a mocked crudit-studio and a temporary translations directory.
 */
class TranslationCommandsTest extends TestCase
{
    private string $root;

    private string $translationsDir;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/crudit-translation-provider-' . bin2hex(random_bytes(6));
        $this->translationsDir = $this->root . '/project/translations';
        mkdir($this->translationsDir, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testPullWritesTheTranslationsOfCruditStudioInTheTranslationsDirectory(): void
    {
        $tester = new CommandTester($this->createPullCommand([
            'messages' => ['fr' => ['field.name' => 'Nom'], 'en' => ['field.name' => 'Name']],
            'validators+intl-icu' => ['fr' => ['error.required' => 'Champ obligatoire']],
        ]));

        $tester->execute(['provider' => 'crudit', '--force' => true, '--format' => 'xlf']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertFileExists($this->translationsDir . '/messages.fr.xlf');
        self::assertFileExists($this->translationsDir . '/messages.en.xlf');
        self::assertStringContainsString('Nom', (string)file_get_contents($this->translationsDir . '/messages.fr.xlf'));
        self::assertStringContainsString('Name', (string)file_get_contents($this->translationsDir . '/messages.en.xlf'));
        self::assertSame(
            ['messages.en.xlf', 'messages.fr.xlf', 'validators+intl-icu.fr.xlf'],
            $this->listFiles($this->translationsDir)
        );
    }

    public function testPullNeverWritesOutsideTheTranslationsDirectory(): void
    {
        $tester = new CommandTester($this->createPullCommand([
            'messages' => ['fr' => ['field.name' => 'Nom']],
            '../../outside' => ['fr' => ['pwned' => 'yes']],
        ]));

        try {
            $tester->execute(['provider' => 'crudit', '--force' => true, '--format' => 'xlf']);
            self::fail('A ProviderException was expected.');
        } catch (ProviderException $e) {
            self::assertStringContainsString('invalid domain', $e->getMessage());
        }

        self::assertFileDoesNotExist($this->root . '/outside.fr.xlf');
        self::assertSame([], $this->listFiles($this->translationsDir), 'nothing is written when the response is refused');
        self::assertSame([], $this->listFiles($this->root . '/project', false), 'no file next to the translations directory');
    }

    public function testPushSendsTheLocalTranslationsToCruditStudio(): void
    {
        file_put_contents($this->translationsDir . '/messages.fr.xlf', <<<'XLIFF'
            <?xml version="1.0" encoding="utf-8"?>
            <xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" version="1.2">
                <file source-language="fr" target-language="fr" datatype="plaintext" original="file.ext">
                    <body>
                        <trans-unit id="1" resname="field.name">
                            <source>field.name</source>
                            <target>Nom</target>
                        </trans-unit>
                    </body>
                </file>
            </xliff>
            XLIFF);

        $pushed = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$pushed) {
            if ($method === 'POST') {
                $pushed[] = ['url' => $url, 'body' => json_decode($options['body'], true)];
            }

            return new JsonMockResponse([]);
        });
        $tester = new CommandTester($this->createPushCommand($client));

        $tester->execute(['provider' => 'crudit', '--force' => true, '--domains' => ['messages'], '--locales' => ['fr']]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertCount(1, $pushed);
        self::assertSame('https://crudit-studio.example.com/api/project/translation/push/mycode', $pushed[0]['url']);
        self::assertSame(
            [['key' => 'field.name', 'locale' => 'fr', 'domain' => 'messages', 'content' => 'Nom']],
            $pushed[0]['body']['translations']
        );
    }

    /**
     * @param array<string, mixed> $response
     */
    private function createPullCommand(array $response): TranslationPullCommand
    {
        $client = new MockHttpClient(fn () => new JsonMockResponse($response));

        $writer = new TranslationWriter();
        $writer->addDumper('xlf', new XliffFileDumper());
        $reader = new TranslationReader();
        $reader->addLoader('xlf', new XliffFileLoader());

        return new TranslationPullCommand(
            $this->createProviders($client),
            $writer,
            $reader,
            'en',
            [$this->translationsDir],
            ['fr', 'en']
        );
    }

    private function createPushCommand(MockHttpClient $client): TranslationPushCommand
    {
        $reader = new TranslationReader();
        $reader->addLoader('xlf', new XliffFileLoader());

        return new TranslationPushCommand($this->createProviders($client), $reader, [$this->translationsDir], ['fr', 'en']);
    }

    private function createProviders(MockHttpClient $client): TranslationProviderCollection
    {
        $provider = (new CruditProviderFactory($client))
            ->create(new Dsn('crudit://mycode:mytoken@crudit-studio.example.com'));

        // Same wrapper as the one the FrameworkBundle puts around the providers (config domains and locales).
        return new TranslationProviderCollection(['crudit' => new FilteringProvider($provider, ['fr', 'en'])]);
    }

    /**
     * @return list<string>
     */
    private function listFiles(string $directory, bool $recursive = true): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        $iterator = $recursive
            ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS))
            : new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS);
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = $file->getFilename();
            }
        }
        sort($files);

        return $files;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
}
