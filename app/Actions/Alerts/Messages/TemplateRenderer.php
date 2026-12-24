<?php

namespace App\Actions\Alerts\Messages;

use App\Actions\Alerts\Graphs\AlertGraphs;
use App\Enums\AlertCondition;
use App\Support\EngineLog;
use Keepsuit\Liquid\Environment;
use Keepsuit\Liquid\EnvironmentFactory;
use Keepsuit\Liquid\Exceptions\LiquidException;
use Keepsuit\Liquid\Render\ResourceLimits;

/**
 * Renders a template's Liquid for one alert. Templates are written by admins and stored in the
 * database, so they are only ever parsed from strings and rendered (never compiled to PHP), no
 * file system is set (so `{% render %}` can't read files), and resource limits stop a runaway
 * loop. The subject and short line are rendered from the raw context (they're plain text); the
 * body from a Markdown-escaped copy ({@see MarkdownSafe}).
 *
 * If a template fails at send time, the built-in template is used and the failure logged, so an
 * alert is never lost to a template mistake.
 */
class TemplateRenderer
{
    private ?Environment $env = null;

    private ?Environment $strictEnv = null;

    /**
     * @param  array<string, mixed>|null  $content  null means the built-in template
     * @param  array<string, mixed>  $context
     */
    public function render(?array $content, ?string $condition, bool $recovery, array $context): RenderedMessage
    {
        if ($content !== null) {
            try {
                return $this->renderContent($content, $condition, $recovery, $context);
            } catch (\Throwable $e) {
                EngineLog::warning('alert: template failed, sent the built-in one', [
                    'error' => mb_substr($e->getMessage(), 0, 300),
                ]);
                $fallback = $this->renderContent(BuiltinTemplate::content(), $condition, $recovery, $context);

                return new RenderedMessage($fallback->subject, $fallback->markdown, $fallback->short, true);
            }
        }

        return $this->renderContent(BuiltinTemplate::content(), $condition, $recovery, $context);
    }

    /**
     * Problems with a template, for the editor: syntax errors (which block saving) and, rendered
     * against sample data, unknown variables or filters (warnings).
     *
     * @param  array<string, mixed>  $content
     * @param  callable(?AlertCondition, bool): array<string, mixed>  $sample
     * @return array{errors: array<string, string>, warnings: array<string, string>}
     */
    public function check(array $content, callable $sample): array
    {
        $errors = [];
        $warnings = [];
        $versions = TemplateContent::normalise($content)['versions'];
        foreach ($versions as $key => $version) {
            $condition = $key === 'general' ? null : AlertCondition::tryFrom($key);
            foreach (['alert', 'recovery'] as $which) {
                $context = $sample($condition, $which === 'recovery');
                foreach (TemplateContent::FIELDS as $field) {
                    $source = $version[$which][$field];
                    if ($source === '') {
                        continue;
                    }
                    $path = "versions.{$key}.{$which}.{$field}";
                    try {
                        $template = $this->env()->parseString($source);
                    } catch (LiquidException $e) {
                        $errors[$path] = self::message($e);

                        continue;
                    }
                    try {
                        $data = $field === 'body' ? MarkdownSafe::context($context) : $context;
                        $this->strictEnv()->parseString($source)->render($this->strictEnv()->newRenderContext(data: $data));
                    } catch (\Throwable $e) {
                        $warnings[$path] = self::message($e);
                    }
                    unset($template);
                }
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $context
     */
    private function renderContent(array $content, ?string $condition, bool $recovery, array $context): RenderedMessage
    {
        $parts = TemplateContent::pick($content, $condition, $recovery);
        $subject = self::oneLine($this->renderString($parts['subject'], $context));
        $body = trim($this->renderString($parts['body'], MarkdownSafe::context($context)));
        $short = $parts['short'] !== '' ? self::oneLine($this->renderString($parts['short'], $context)) : $subject;

        return new RenderedMessage(mb_substr($subject, 0, 255), $body, $short);
    }

    /** @param array<string, mixed> $data */
    private function renderString(string $source, array $data): string
    {
        if ($source === '') {
            return '';
        }
        $env = $this->env();

        return $env->parseString($source)->render($env->newRenderContext(data: $data));
    }

    private function env(): Environment
    {
        return $this->env ??= self::build(strict: false);
    }

    private function strictEnv(): Environment
    {
        return $this->strictEnv ??= self::build(strict: true);
    }

    private static function build(bool $strict): Environment
    {
        return EnvironmentFactory::new()
            ->setStrictVariables($strict)
            ->setStrictFilters(true)
            ->setRethrowErrors(true)
            ->setLazyParsing(false)
            ->registerTag(GraphTag::class)
            ->setResourceLimits(new ResourceLimits(
                renderLengthLimit: 100_000,
                renderScoreLimit: 50_000,
                assignScoreLimit: 5_000,
                cumulativeRenderScoreLimit: 100_000,
                cumulativeAssignScoreLimit: 10_000,
            ))
            ->build();
    }

    private static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', AlertGraphs::strip($text)));
    }

    private static function message(\Throwable $e): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $e->getMessage())), 0, 300);
    }
}
