<?php

declare(strict_types=1);

namespace MauticPlugin\KopexaMcpBundle\Tests\Functional;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * A real Mautic with this plugin, installed once per test run and served by PHP's built-in web server.
 *
 * Environment: MAUTIC_DIR (a Composer-based Mautic 7 with the plugin), DB_HOST, DB_PORT, DB_NAME, DB_USER,
 * DB_PASSWORD and PORT (of the web server, 8080 by default).
 */
final class MauticInstallation
{
    public const ADMIN_USERNAME = 'admin';
    public const ADMIN_PASSWORD = 'Functional-Test-Passw0rd!';

    private static ?self $instance = null;

    public readonly string $baseUrl;
    public readonly HttpClientInterface $http;
    private readonly \PDO $database;

    /** @var array<string, McpClient> */
    private array $mcpClients = [];

    /**
     * Returns the installation all tests share, and creates it on the first call.
     *
     * @return self the running Mautic
     */
    public static function instance(): self
    {
        return self::$instance ??= new self(self::environmentVariable('MAUTIC_DIR'), getenv('PORT') ?: '8080');
    }

    /**
     * Installs Mautic, configures the sign-in and starts the web server.
     *
     * @param string $directory the Composer project of Mautic
     * @param string $port      the port of the web server
     */
    private function __construct(private readonly string $directory, string $port)
    {
        $this->baseUrl = 'http://127.0.0.1:'.$port;
        $this->http    = HttpClient::create(['timeout' => 300]);

        $this->install();
        $this->configureSignIn();
        $this->startServer($port);
    }

    /**
     * Runs a console command of Mautic and fails if the command fails.
     *
     * @param string ...$arguments the command and its arguments
     *
     * @return string the output
     */
    public function console(string ...$arguments): string
    {
        $process = new Process([PHP_BINARY, '-d', 'memory_limit=-1', $this->directory.'/bin/console', ...$arguments], timeout: 600);
        $process->mustRun();

        return $process->getOutput().$process->getErrorOutput();
    }

    /**
     * Changes parameters in Mautic's config/local.php and clears the cache. MCP clients asked for after it open a new session.
     *
     * @param array<string, mixed> $changes the new values by parameter name
     */
    public function setParameters(array $changes): void
    {
        $file       = $this->directory.'/config/local.php';
        $parameters = [];
        include $file;
        file_put_contents($file, "<?php\n\$parameters = ".var_export(array_replace($parameters, $changes), true).";\n");
        (new Filesystem())->remove(glob($this->directory.'/var/cache/*') ?: []);
        $this->mcpClients = [];
    }

    /**
     * Calls Mautic's REST API as the administrator.
     *
     * @param string               $method the HTTP method
     * @param string               $path   the path after /api/
     * @param array<string, mixed> $fields the form fields to send
     *
     * @return array<string, mixed> the decoded answer
     */
    public function api(string $method, string $path, array $fields = []): array
    {
        return $this->http->request($method, $this->baseUrl.'/api/'.$path, [
            'auth_basic' => [self::ADMIN_USERNAME, self::ADMIN_PASSWORD],
            'headers'    => ['Accept' => 'application/json'],
            'body'       => $fields,
        ])->toArray();
    }

    /**
     * Reads rows from Mautic's database.
     *
     * @param string $sql           the query
     * @param mixed  ...$parameters the values of its placeholders
     *
     * @return list<array<string, mixed>> the rows
     */
    public function rows(string $sql, mixed ...$parameters): array
    {
        $statement = $this->database()->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Reads one value from Mautic's database.
     *
     * @param string $sql           the query
     * @param mixed  ...$parameters the values of its placeholders
     *
     * @return mixed the first column of the first row, or null without a row
     */
    public function value(string $sql, mixed ...$parameters): mixed
    {
        $row = $this->rows($sql, ...$parameters)[0] ?? [];

        return array_shift($row);
    }

    /**
     * Changes rows in Mautic's database.
     *
     * @param string $sql           the statement
     * @param mixed  ...$parameters the values of its placeholders
     */
    public function execute(string $sql, mixed ...$parameters): void
    {
        $this->database()->prepare($sql)->execute($parameters);
    }

    /**
     * Returns an MCP client that signed in as the administrator, one per list of scopes.
     *
     * @param list<string> $scopes the scopes to ask for and to approve
     *
     * @return McpClient the client, with its session open
     */
    public function mcpClient(array $scopes): McpClient
    {
        return $this->mcpClients[implode(' ', $scopes)] ??= new McpClient(
            $this->http,
            $this->baseUrl,
            (new SignIn($this, self::ADMIN_USERNAME, self::ADMIN_PASSWORD))->accessToken($scopes)
        );
    }

    /** Installs Mautic with an empty database and loads the plugins. */
    private function install(): void
    {
        $this->console(
            'mautic:install',
            $this->baseUrl,
            '--force',
            '--db_host='.self::environmentVariable('DB_HOST'),
            '--db_port='.(getenv('DB_PORT') ?: '3306'),
            '--db_name='.self::environmentVariable('DB_NAME'),
            '--db_user='.self::environmentVariable('DB_USER'),
            '--db_password='.self::environmentVariable('DB_PASSWORD'),
            '--admin_username='.self::ADMIN_USERNAME,
            '--admin_password='.self::ADMIN_PASSWORD,
            '--admin_email=admin@example.com',
            '--admin_firstname=Admin',
            '--admin_lastname=Test'
        );
        $this->setParameters(['api_enabled' => true, 'api_enable_basic_auth' => true, 'mailer_dsn' => 'null://null']);
        $this->console('mautic:plugins:reload');
    }

    /** Gives kopexa/mautic-oauth-bundle new keys. */
    private function configureSignIn(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        $this->setParameters([
            'kopexa_oauth_private_key'    => $privateKey,
            'kopexa_oauth_encryption_key' => bin2hex(random_bytes(32)),
        ]);
    }

    /**
     * Starts the web server and stops it at the end of the test run.
     *
     * @param string $port the port to listen on
     *
     * @throws \RuntimeException when the login page does not answer within a minute
     */
    private function startServer(string $port): void
    {
        $server = new Process(
            [
                PHP_BINARY, '-d', 'memory_limit=512M', '-d', 'opcache.revalidate_freq=0', '-d', 'log_errors=1',
                '-d', 'error_log='.$this->directory.'/var/logs/web-server.log', '-S', '127.0.0.1:'.$port, __DIR__.'/router.php',
            ],
            $this->directory.'/docroot',
            ['PHP_CLI_SERVER_WORKERS' => '4'],
            timeout: null
        );
        $server->disableOutput();
        $server->start();
        register_shutdown_function(static fn () => $server->stop());

        for ($second = 0; $second < 60; ++$second) {
            try {
                if (200 === $this->http->request('GET', $this->baseUrl.'/s/login')->getStatusCode()) {
                    return;
                }
            } catch (TransportExceptionInterface) {
            }
            sleep(1);
        }

        throw new \RuntimeException('The web server did not start.');
    }

    /**
     * Returns the connection to Mautic's database, opened on the first call.
     *
     * @return \PDO the connection
     */
    private function database(): \PDO
    {
        return $this->database ??= new \PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', self::environmentVariable('DB_HOST'), getenv('DB_PORT') ?: '3306', self::environmentVariable('DB_NAME')),
            self::environmentVariable('DB_USER'),
            self::environmentVariable('DB_PASSWORD')
        );
    }

    /**
     * Returns a variable the tests cannot run without.
     *
     * @param string $name the name of the variable
     *
     * @return string its value
     *
     * @throws \RuntimeException when it is not set
     */
    private static function environmentVariable(string $name): string
    {
        $value = getenv($name);
        if (false === $value) {
            throw new \RuntimeException(sprintf('The functional tests need the environment variable %s.', $name));
        }

        return $value;
    }
}
