<?php
declare(strict_types=1);

use Cake\Log\Engine\ArrayLog;
use Cake\Log\Log;
use Crustum\Mcp\Server;
use Crustum\Mcp\Server\Attributes\Uri;
use Crustum\Mcp\Server\Skill;
use Crustum\Mcp\Server\Skills\DirectorySkill;
use Crustum\Mcp\Support\McpConfig;
use Crustum\Mcp\Test\Fixtures\ArrayTransport;
use Crustum\Mcp\Test\Fixtures\ExampleServer;
use Crustum\Mcp\Test\Fixtures\HouseStyleSkill;
use Crustum\Mcp\Test\Fixtures\LastLogLineResource;
use Crustum\Mcp\Test\Fixtures\ReleaseChecklistSkill;
use Crustum\Mcp\Test\Fixtures\SkillsServer;
use Crustum\Mcp\Test\Fixtures\TeamReleaseChecklistSkill;

/**
 * Dispatch a JSON-RPC message through a skill server and decode the reply.
 *
 * @param \Crustum\Mcp\Server $server Server under test
 * @param \Crustum\Mcp\Test\Fixtures\ArrayTransport $transport In-memory transport
 * @param string $method JSON-RPC method name
 * @param array<string, mixed> $params JSON-RPC params
 * @return array<string, mixed>
 */
function skillRequest(Server $server, ArrayTransport $transport, string $method, array $params = []): array
{
    $server->handle(json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => ['_meta' => protocolMeta(), ...$params],
    ]));

    return json_decode((string)end($transport->sent), true);
}

/**
 * Build a directory skill with a SKILL.md file in a temporary directory.
 *
 * @param string $directory Skill directory
 * @param string $frontmatter YAML frontmatter body
 * @return \Crustum\Mcp\Server\Skill
 */
function temporarySkill(string $directory, string $frontmatter = "name: demo\ndescription: A demo skill."): Skill
{
    if (!is_dir($directory)) {
        mkdir($directory, 0777, true);
    }

    file_put_contents($directory . '/SKILL.md', "---\n{$frontmatter}\n---\n\n# Demo\n");

    return new DirectorySkill($directory);
}

beforeEach(function (): void {
    $this->transport = new ArrayTransport();
    $this->server = new SkillsServer($this->transport);
    $this->server->start();

    $this->directory = __DIR__ . '/../../Fixtures/Skills/release-checklist';
    $this->temporary = sys_get_temp_dir() . '/mcp-skill-' . bin2hex(random_bytes(6));
});

afterEach(function (): void {
    removeDirectoryTree($this->temporary);
    McpConfig::delete('skills_path');
    McpConfig::delete('testing.house_style');
});

it('declares the skills extension and the resources capability', function (): void {
    $capabilities = skillRequest($this->server, $this->transport, 'server/discover')['result']['capabilities'];

    expect($capabilities)->toHaveKey('resources')
        ->and($capabilities['extensions'])->toHaveKey('io.modelcontextprotocol/skills');

    $server = new ExampleServer($this->transport);
    $server->start();

    expect(skillRequest($server, $this->transport, 'server/discover')['result']['capabilities'])->not->toHaveKey('extensions');
});

it('lists skills with their frontmatter and a manifest of every file', function (): void {
    $result = skillRequest($this->server, $this->transport, 'skills/list')['result'];

    expect($result)->toHaveKeys(['resultType', 'ttlMs', 'cacheScope'])
        ->and($result['skills'])->toBe([[
            'uri' => 'skill://release-checklist/SKILL.md',
            'frontmatter' => [
                'name' => 'release-checklist',
                'description' => 'Prepare a release using the bundled checklist.',
                'license' => 'MIT',
                'compatibility' => 'Requires a project with a changelog.',
                'metadata' => ['version' => '1.0'],
                'allowed-tools' => 'Read',
            ],
            'resources' => [
                [
                    'uri' => 'skill://release-checklist/SKILL.md',
                    'digest' => 'sha256:' . hash_file('sha256', $this->directory . '/SKILL.md'),
                    'size' => filesize($this->directory . '/SKILL.md'),
                ],
                [
                    'uri' => 'skill://release-checklist/references/checklist.md',
                    'digest' => 'sha256:' . hash_file('sha256', $this->directory . '/references/checklist.md'),
                    'size' => filesize($this->directory . '/references/checklist.md'),
                ],
            ],
        ]]);
});

it('gets a skill by the uri of its SKILL.md', function (): void {
    $list = skillRequest($this->server, $this->transport, 'skills/list')['result']['skills'][0];
    $get = skillRequest($this->server, $this->transport, 'skills/get', ['uri' => 'skill://release-checklist/SKILL.md']);

    expect($get['result']['skill'])->toBe($list);

    expect(skillRequest($this->server, $this->transport, 'skills/get', ['uri' => 'skill://missing/SKILL.md'])['error']['code'])->toBe(-32602)
        ->and(skillRequest($this->server, $this->transport, 'skills/get', ['uri' => ['skill://release-checklist/SKILL.md']])['error']['code'])->toBe(-32602);
});

it('lists only SKILL.md as a resource but reads every skill file', function (): void {
    $resources = array_values(array_filter(
        skillRequest($this->server, $this->transport, 'resources/list')['result']['resources'],
        fn(array $resource): bool => str_starts_with($resource['uri'], 'skill://'),
    ));

    expect($resources)->toHaveCount(1)
        ->and($resources[0])->toMatchArray([
            'uri' => 'skill://release-checklist/SKILL.md',
            'name' => 'release-checklist',
            'title' => 'release-checklist',
            'description' => 'Prepare a release using the bundled checklist.',
            'mimeType' => 'text/markdown',
        ]);

    $read = skillRequest($this->server, $this->transport, 'resources/read', ['uri' => 'skill://release-checklist/references/checklist.md']);

    expect($read['result']['contents'][0]['text'])->toBe(file_get_contents($this->directory . '/references/checklist.md'));
});

it('hides skills that should not register', function (): void {
    McpConfig::write('testing.house_style', false);

    $server = new class ($this->transport) extends ExampleServer
    {
        protected array $skills = [HouseStyleSkill::class, ReleaseChecklistSkill::class];
    };
    $server->start();

    expect(array_column(skillRequest($server, $this->transport, 'skills/list')['result']['skills'], 'uri'))
        ->toBe(['skill://release-checklist/SKILL.md'])
        ->and(skillRequest($server, $this->transport, 'skills/get', ['uri' => 'skill://house-style/SKILL.md'])['error']['code'])
        ->toBe(-32602)
        ->and(skillRequest($server, $this->transport, 'resources/read', ['uri' => 'skill://house-style/SKILL.md'])['error']['code'])
        ->toBe(-32602)
        ->and(array_column(skillRequest($server, $this->transport, 'resources/list')['result']['resources'], 'uri'))
        ->not->toContain('skill://house-style/SKILL.md');
});

it('registers a skill folder by its path', function (): void {
    $server = new class ($this->transport) extends ExampleServer
    {
        protected array $skills = [__DIR__ . '/../../Fixtures/Skills/house-style', ReleaseChecklistSkill::class];
    };
    $server->start();

    expect(array_column(skillRequest($server, $this->transport, 'skills/list')['result']['skills'], 'uri'))->toBe([
        'skill://house-style/SKILL.md',
        'skill://release-checklist/SKILL.md',
    ])->and(skillRequest($server, $this->transport, 'resources/read', ['uri' => 'skill://house-style/SKILL.md'])['result']['contents'][0]['text'])
        ->toContain('Be brief.');
});

it('uses the uri attribute as the skill uri', function (): void {
    $skill = new TeamReleaseChecklistSkill();

    expect($skill->uri())->toBe('skill://team/release-checklist/SKILL.md')
        ->and(array_column($skill->toArray()['resources'], 'uri'))->toBe([
            'skill://team/release-checklist/SKILL.md',
            'skill://team/release-checklist/references/checklist.md',
        ]);
});

it('resolves relative paths from the skills base path and skips dotfiles', function (): void {
    $base = $this->temporary . '/resources';
    McpConfig::write('skills_path', $base);

    try {
        mkdir($base . '/skills/release-checklist/references', 0777, true);
        copy($this->directory . '/SKILL.md', $base . '/skills/release-checklist/SKILL.md');
        copy($this->directory . '/references/checklist.md', $base . '/skills/release-checklist/references/checklist.md');
        file_put_contents($base . '/skills/release-checklist/.env', 'SECRET=1');

        $skill = new DirectorySkill('skills/release-checklist');

        expect($skill->directory())->toBe($base . DS . 'skills' . DS . 'release-checklist')
            ->and($skill->files())->toBe(['SKILL.md', 'references/checklist.md']);
    } finally {
        removeDirectoryTree($base);
        McpConfig::delete('skills_path');
    }
});

it('requires a valid name and a description in the frontmatter', function (string $frontmatter, string $message): void {
    $skill = temporarySkill($this->temporary . '/demo', $frontmatter);

    expect(fn(): array => $skill->frontmatter())->toThrow(InvalidArgumentException::class, $message);
})->with([
    'missing description' => ['name: demo', 'The description field is required.'],
    'empty description' => ["name: demo\ndescription: ''", 'The description field is required.'],
    'long description' => ["name: demo\ndescription: " . str_repeat('a', 1025), 'The description field must not be greater than 1024 characters.'],
    'uppercase name' => ["name: Demo\ndescription: A demo skill.", 'The name field format is invalid.'],
    'path in name' => ["name: ../demo\ndescription: A demo skill.", 'The name field format is invalid.'],
    'long name' => ['name: ' . str_repeat('a', 65) . "\ndescription: A demo skill.", 'The name field must not be greater than 64 characters.'],
    'long compatibility' => ["name: demo\ndescription: A demo skill.\ncompatibility: " . str_repeat('a', 501), 'The compatibility field must not be greater than 500 characters.'],
    'nested metadata' => ["name: demo\ndescription: A demo skill.\nmetadata:\n  owner:\n    team: core", 'The metadata.owner field must be a string.'],
    'scalar frontmatter' => ['demo', 'The frontmatter must be a YAML mapping.'],
    'invalid yaml' => ["name: [demo\ndescription: A demo skill.", 'has an invalid SKILL.md frontmatter'],
    'php object tag' => ["name: demo\ndescription: A demo skill.\nobject: !php/object 'O:8:\"stdClass\":0:{}'", 'has an invalid SKILL.md frontmatter'],
    'name not matching the directory' => ["name: other\ndescription: A demo skill.", 'must match its directory'],
]);

it('requires a SKILL.md with a frontmatter block', function (): void {
    $skill = temporarySkill($this->temporary . '/demo');
    file_put_contents($this->temporary . '/demo/SKILL.md', "# Demo\n");

    expect(fn(): array => $skill->frontmatter())->toThrow(InvalidArgumentException::class, 'The SKILL.md file must start with a YAML frontmatter block.');
});

it('keeps frontmatter dates as written', function (): void {
    $skill = temporarySkill($this->temporary . '/demo', "name: demo\ndescription: A demo skill.\nupdated: 2024-01-01\nreleased: 2024-01-01T10:30:00+02:00");

    expect($skill->frontmatter())->toMatchArray([
        'updated' => '2024-01-01',
        'released' => '2024-01-01T10:30:00+02:00',
    ]);
});

it('requires the uri attribute to end with the skill name and SKILL.md', function (): void {
    temporarySkill($this->temporary . '/demo');

    $missingFile = new #[Uri('skill://team/demo')] class ($this->temporary . '/demo') extends DirectorySkill
    {
    };

    $otherName = new #[Uri('skill://team/other/SKILL.md')] class ($this->temporary . '/demo') extends DirectorySkill
    {
    };

    expect(fn(): string => $missingFile->uri())->toThrow(InvalidArgumentException::class, 'must end with [/demo/SKILL.md]')
        ->and(fn(): string => $otherName->uri())->toThrow(InvalidArgumentException::class, 'must end with [/demo/SKILL.md]');
});

it('reports and skips invalid skills without affecting other resources', function (): void {
    Log::setConfig('skills-invalid-test', [
        'className' => ArrayLog::class,
        'levels' => ['error'],
    ]);

    try {
        temporarySkill($this->temporary . '/broken', "name: Broken\ndescription: A broken skill.");
        temporarySkill($this->temporary . '/first/demo');
        temporarySkill($this->temporary . '/second/demo');

        $server = new class ($this->transport) extends ExampleServer
        {
            public array $skills = [];
        };
        $server->skills = [
            $this->temporary . '/broken',
            $this->temporary . '/missing',
            $this->temporary . '/first/demo',
            $this->temporary . '/second/demo',
            ReleaseChecklistSkill::class,
        ];
        $server->start();

        $resource = new LastLogLineResource();

        expect(array_column(skillRequest($server, $this->transport, 'skills/list')['result']['skills'], 'uri'))
            ->toBe(['skill://demo/SKILL.md', 'skill://release-checklist/SKILL.md'])
            ->and(array_column(skillRequest($server, $this->transport, 'resources/list')['result']['resources'], 'uri'))
            ->toContain($resource->uri(), 'skill://demo/SKILL.md', 'skill://release-checklist/SKILL.md')
            ->and(skillRequest($server, $this->transport, 'resources/read', ['uri' => $resource->uri()]))
            ->toHaveKey('result')
            ->and(skillRequest($server, $this->transport, 'resources/read', ['uri' => 'skill://demo/SKILL.md'])['result']['contents'][0]['text'])
            ->toContain('# Demo');

        $logged = implode(' ', Log::engine('skills-invalid-test')->read());

        expect($logged)->toContain('The name field format is invalid.')
            ->and($logged)->toContain('does not exist')
            ->and($logged)->toContain('is already registered');
    } finally {
        Log::reset();
    }
});

it('validates skills/list pagination', function (): void {
    $server = new class ($this->transport) extends ExampleServer
    {
        protected array $skills = [HouseStyleSkill::class, ReleaseChecklistSkill::class];
    };
    $server->start();

    $first = skillRequest($server, $this->transport, 'skills/list', ['per_page' => 1])['result'];
    $second = skillRequest($server, $this->transport, 'skills/list', ['per_page' => 1, 'cursor' => $first['nextCursor']])['result'];

    expect(array_column($first['skills'], 'uri'))->toBe(['skill://house-style/SKILL.md'])
        ->and(array_column($second['skills'], 'uri'))->toBe(['skill://release-checklist/SKILL.md'])
        ->and($second)->not->toHaveKey('nextCursor')
        ->and(skillRequest($server, $this->transport, 'skills/list', ['per_page' => 0])['error']['code'])->toBe(-32602)
        ->and(skillRequest($server, $this->transport, 'skills/list', ['per_page' => '1'])['error']['code'])->toBe(-32602)
        ->and(skillRequest($server, $this->transport, 'skills/list', ['cursor' => 1])['error']['code'])->toBe(-32602);
});

it('reads skill files by their encoded or unencoded uri', function (): void {
    temporarySkill($this->temporary . '/demo');
    mkdir($this->temporary . '/demo/ref', 0777, true);
    file_put_contents($this->temporary . '/demo/ref/a (1).md', 'Notes');
    file_put_contents($this->temporary . '/demo/logo.png', $png = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1f\x15\xc4\x89");

    $server = new class ($this->transport) extends ExampleServer
    {
        public array $skills = [];
    };
    $server->skills = [$this->temporary . '/demo'];
    $server->start();

    $manifest = array_column(skillRequest($server, $this->transport, 'skills/get', ['uri' => 'skill://demo/SKILL.md'])['result']['skill']['resources'], 'uri');
    $binary = skillRequest($server, $this->transport, 'resources/read', ['uri' => 'skill://demo/logo.png'])['result']['contents'][0];

    expect($manifest)->toBe(['skill://demo/SKILL.md', 'skill://demo/logo.png', 'skill://demo/ref/a%20%281%29.md'])
        ->and(skillRequest($server, $this->transport, 'resources/read', ['uri' => 'skill://demo/ref/a%20%281%29.md'])['result']['contents'][0]['text'])->toBe('Notes')
        ->and(skillRequest($server, $this->transport, 'resources/read', ['uri' => 'skill://demo/ref/a%20(1).md'])['result']['contents'][0]['text'])->toBe('Notes')
        ->and($binary['blob'])->toBe(base64_encode($png))
        ->and($binary['mimeType'])->toBe('image/png');
});

it('never serves files outside the skill directory', function (): void {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Requires POSIX symlinks.');
    }

    $skill = temporarySkill($this->temporary . '/demo');
    file_put_contents($this->temporary . '/secret.txt', 'secret');
    symlink($this->temporary . '/secret.txt', $this->temporary . '/demo/linked.txt');
    symlink($this->temporary, $this->temporary . '/demo/parent');

    $server = new class ($this->transport) extends ExampleServer
    {
        public array $skills = [];
    };
    $server->skills = [$skill];
    $server->start();

    expect($skill->files())->toBe(['SKILL.md'])
        ->and(fn(): string => $skill->read('../secret.txt'))->toThrow(InvalidArgumentException::class, 'is not readable')
        ->and(fn(): string => $skill->read('linked.txt'))->toThrow(InvalidArgumentException::class, 'is not readable');

    foreach (['skill://demo/linked.txt', 'skill://demo/../secret.txt', 'skill://demo/parent/secret.txt'] as $uri) {
        expect(skillRequest($server, $this->transport, 'resources/read', ['uri' => $uri])['error']['code'])->toBe(-32602);
    }
});

it('refuses skills over the file count limit', function (): void {
    $skill = temporarySkill($this->temporary . '/demo');

    foreach (range(1, Skill::MAX_FILES) as $index) {
        touch($this->temporary . "/demo/{$index}.txt");
    }

    expect(fn(): array => $skill->files())->toThrow(InvalidArgumentException::class, 'must not contain more than 512 files or 16 MiB');
});

it('refuses skills over the size limit', function (): void {
    $skill = temporarySkill($this->temporary . '/demo');

    $handle = fopen($this->temporary . '/demo/large.bin', 'w');
    ftruncate($handle, Skill::MAX_SIZE + 1);
    fclose($handle);

    expect(fn(): array => $skill->files())->toThrow(InvalidArgumentException::class, 'must not contain more than 512 files or 16 MiB')
        ->and(fn(): string => $skill->read('large.bin'))->toThrow(InvalidArgumentException::class, 'is not readable');
});

it('skips dot directories', function (): void {
    $skill = temporarySkill($this->temporary . '/demo');
    mkdir($this->temporary . '/demo/.git', 0777, true);
    file_put_contents($this->temporary . '/demo/.git/config', 'secret');

    expect($skill->files())->toBe(['SKILL.md']);
});

it('serves inline skills registered at boot', function (): void {
    $server = new class ($this->transport) extends ExampleServer
    {
        protected function boot(): void
        {
            $this->skills = [Skill::make(
                name: 'deploy',
                description: 'Deploy the app: staging, then production.',
                instructions: '# Deploy',
                files: ['references/steps.md' => "1. Ship it.\n"],
            )];
        }
    };
    $server->start();

    $skillMd = "---\nname: deploy\ndescription: 'Deploy the app: staging, then production.'\n---\n\n# Deploy\n";

    $entry = [
        'uri' => 'skill://deploy/SKILL.md',
        'frontmatter' => ['name' => 'deploy', 'description' => 'Deploy the app: staging, then production.'],
        'resources' => [
            ['uri' => 'skill://deploy/SKILL.md', 'digest' => 'sha256:' . hash('sha256', $skillMd), 'size' => strlen($skillMd)],
            ['uri' => 'skill://deploy/references/steps.md', 'digest' => 'sha256:' . hash('sha256', "1. Ship it.\n"), 'size' => 12],
        ],
    ];

    expect(skillRequest($server, $this->transport, 'server/discover')['result']['capabilities']['extensions'])->toHaveKey('io.modelcontextprotocol/skills')
        ->and(skillRequest($server, $this->transport, 'skills/list')['result']['skills'])->toBe([$entry])
        ->and(skillRequest($server, $this->transport, 'skills/get', ['uri' => 'skill://deploy/SKILL.md'])['result']['skill'])->toBe($entry)
        ->and(skillRequest($server, $this->transport, 'resources/read', ['uri' => 'skill://deploy/SKILL.md'])['result']['contents'][0]['text'])->toBe($skillMd)
        ->and(skillRequest($server, $this->transport, 'resources/read', ['uri' => 'skill://deploy/references/steps.md'])['result']['contents'][0]['text'])->toBe("1. Ship it.\n")
        ->and(skillRequest($server, $this->transport, 'resources/read', ['uri' => 'skill://deploy/missing.md'])['error']['code'])->toBe(-32602);
});

it('validates inline skill names', function (): void {
    Skill::make('Bad Name', 'A demo skill.', '# Demo')->frontmatter();
})->throws(InvalidArgumentException::class, 'The name field format is invalid.');

it('refuses inline skills over the file count limit', function (): void {
    $files = array_fill_keys(array_map(fn(int $index): string => "file-{$index}.md", range(1, Skill::MAX_FILES)), 'x');

    Skill::make('demo', 'A demo skill.', '# Demo', $files)->files();
})->throws(InvalidArgumentException::class, 'must not contain more than 512 files or 16 MiB');
