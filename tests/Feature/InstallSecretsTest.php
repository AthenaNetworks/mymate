<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The install scripts (the package's postinst, an image's first boot, the sidecar provisioning and
 * the container entrypoint) handle the database password, APP_KEY, the Reverb secret and the
 * sidecars' API tokens. None of those may reach a command as an argument: a command line is
 * readable by every local user (ps, /proc/<pid>/cmdline) for as long as the command runs, and
 * these scripts run on every install and upgrade. They travel in files and on stdin instead.
 */
class InstallSecretsTest extends TestCase
{
    /** A script without its comment lines, so prose about the old way can't satisfy or trip a check. */
    private function code(string $file): string
    {
        $lines = explode("\n", (string) file_get_contents(base_path($file)));

        return implode("\n", array_filter($lines, fn (string $line) => ! str_starts_with(ltrim($line), '#')));
    }

    /** Asserts the snippets appear in the script in the order given. */
    private function assertInOrder(array $snippets, string $code, string $file): void
    {
        $at = -1;
        foreach ($snippets as $snippet) {
            $next = strpos($code, $snippet, $at + 1);
            $this->assertNotFalse($next, "$file: expected `$snippet` (after the previous step)");
            $at = $next;
        }
    }

    public function test_sidecar_tokens_reach_artisan_in_a_file_not_as_an_argument(): void
    {
        $scripts = [
            'deploy/rusted/provision.sh' => '--from-rusted "$TOKEN_TMP"',
            'deploy/cmr/provision.sh' => '--token-file "$TOKEN_TMP"',
        ];

        foreach ($scripts as $file => $option) {
            $code = $this->code($file);

            $this->assertDoesNotMatchRegularExpression('/--token[ =]/', $code, "$file: the token as an argument");

            // Created 0600 by mktemp and removed however the script ends; written while it is
            // still root's and only then handed to the app user, who has to be able to read it.
            $this->assertInOrder([
                'TOKEN_TMP="$($SUDO mktemp /tmp/mymate-',
                'trap \'$SUDO rm -f "$TOKEN_TMP" || true\' EXIT',
                '| $SUDO tee "$TOKEN_TMP" >/dev/null',
                '$SUDO chown "$APP_USER" "$TOKEN_TMP"',
                'run_as_app php "$APP_DIR/artisan"',
                $option,
            ], $code, $file);
        }
    }

    public function test_the_cmr_health_check_gives_curl_its_header_on_stdin(): void
    {
        $code = $this->code('deploy/cmr/provision.sh');

        $this->assertStringNotContainsString('-H "Authorization', $code);
        $this->assertMatchesRegularExpression(
            '/printf \'Authorization: Bearer %s\\\\n\' "\$TOKEN" \\\\\n\s+\| curl -fsS -H @- /',
            $code,
        );
    }

    public function test_the_database_password_goes_to_psql_on_stdin(): void
    {
        $statements = ['deploy/build/package/postinst' => 2, 'deploy/build/files/firstboot.sh' => 1];

        foreach ($statements as $file => $count) {
            $code = $this->code($file);

            // Every statement that carries a password is printed into psql. ON_ERROR_STOP is what
            // makes psql fail when the statement does (as `-c` did): first boot only writes the
            // new password to .env when the ALTER took.
            $piped = preg_match_all(
                '/printf \'%s\\\\n\' "(?:CREATE|ALTER) ROLE [^\n]* PASSWORD \'[^\n]*\';" \\\\\n\s+\| su postgres -c "psql -X -v ON_ERROR_STOP=1"/',
                $code,
            );
            $this->assertSame($count, $piped, "$file: password statements piped to psql");
            $this->assertSame($count, substr_count($code, "PASSWORD '"), "$file: no other password statement");
        }
    }

    public function test_the_package_creates_env_private_and_opens_it_up_only_at_the_end(): void
    {
        $code = $this->code('deploy/build/package/postinst');

        $this->assertSame(1, substr_count($code, 'cp /usr/share/mymate/env.tmpl'));
        $this->assertInOrder([
            '( umask 077; cp /usr/share/mymate/env.tmpl "$ENVF" )',
            'set_env DB_PASSWORD "$DB_PASS"',
            'chown "$RUN_USER:$RUN_GROUP" "$ENVF"',
            'chmod 640 "$ENVF"',
        ], $code, 'postinst');
    }

    /**
     * Runs each script's own .env helper for real, with a `sed` in front of the real one that
     * notes its arguments: the value has to end up in the file without having been one of them.
     */
    public function test_env_helpers_keep_values_off_seds_command_line(): void
    {
        $sed = trim((string) shell_exec('command -v sed'));
        if ($sed === '' || ! str_contains((string) shell_exec('sed --version 2>/dev/null'), 'GNU')) {
            $this->markTestSkipped('Needs GNU sed, which is what these scripts run on.');
        }

        $helpers = [
            'deploy/build/package/postinst' => 'set_env',
            'deploy/build/files/firstboot.sh' => 'set_env',
            'docker/entrypoint.sh' => 'set_dotenv',
        ];
        $secret = 'base64:s3cr3t/with+slashes/and=padding==';

        foreach ($helpers as $file => $name) {
            $this->assertSame(
                1,
                preg_match('/^'.$name.'\(\) \{\n.*?^\}$/ms', (string) file_get_contents(base_path($file)), $m),
                "$file: the $name helper",
            );

            $dir = sys_get_temp_dir().'/install-secrets-'.uniqid();
            File::ensureDirectoryExists("$dir/bin");
            try {
                file_put_contents("$dir/bin/sed", "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> \"$dir/sed-argv\"\nexec $sed \"\$@\"\n");
                chmod("$dir/bin/sed", 0755);
                file_put_contents("$dir/.env", "APP_NAME=\"My Mate\"\nDB_PASSWORD=\nAPP_URL=http://localhost\n");
                chmod("$dir/.env", 0640);
                file_put_contents("$dir/run.sh", implode("\n", [
                    'set -e',
                    "cd \"$dir\"",
                    "PATH=\"$dir/bin:\$PATH\"",
                    "ENVF=\"$dir/.env\"",
                    $m[0],
                    "$name DB_PASSWORD '$secret'",
                    "$name NEW_KEY appended",
                    '',
                ]));

                (new Process(['sh', "$dir/run.sh"]))->mustRun();

                $this->assertSame(
                    "APP_NAME=\"My Mate\"\nDB_PASSWORD=$secret\nAPP_URL=http://localhost\nNEW_KEY=appended\n",
                    file_get_contents("$dir/.env"),
                    "$file: $name's result",
                );
                $this->assertSame('0640', substr(sprintf('%o', fileperms("$dir/.env")), -4), "$file: .env keeps its mode");

                $argv = (string) file_get_contents("$dir/sed-argv");
                $this->assertStringContainsString('-f -', $argv, "$file: sed takes its expression on stdin");
                $this->assertStringNotContainsString($secret, $argv, "$file: the value on sed's command line");
            } finally {
                File::deleteDirectory($dir);
            }
        }
    }
}
