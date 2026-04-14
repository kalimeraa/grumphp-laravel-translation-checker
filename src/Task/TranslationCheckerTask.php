<?php

declare(strict_types=1);

namespace Kalimeraa\GrumPHPTranslationChecker\Task;

use GrumPHP\Collection\FilesCollection;
use GrumPHP\Fixer\Provider\FixableProcessProvider;
use GrumPHP\Runner\FixableTaskResult;
use GrumPHP\Runner\TaskResult;
use GrumPHP\Runner\TaskResultInterface;
use GrumPHP\Task\AbstractExternalTask;
use GrumPHP\Task\Config\ConfigOptionsResolver;
use GrumPHP\Task\Context\ContextInterface;
use GrumPHP\Task\Context\GitPreCommitContext;
use GrumPHP\Task\Context\RunContext;
use Kalimeraa\GrumPHPTranslationChecker\Parser\LangFileParser;
use Symfony\Component\OptionsResolver\OptionsResolver;

class TranslationCheckerTask extends AbstractExternalTask
{
    private const CONTEXT_NAME = [
        GitPreCommitContext::class => 'pre_commit',
        RunContext::class => 'run',
    ];

    public static function getConfigurableOptions(): ConfigOptionsResolver
    {
        $resolver = new OptionsResolver();
        $resolver->setDefaults([
            'base_lang' => 'en',
            'lang_path' => 'lang',
            'triggered_by' => ['php'],
            'ignore_keys' => [],
            'check_duplicates' => true,
            'auto_fix' => false,
            'auto_stage' => false,
        ]);

        $resolver->addAllowedTypes('base_lang', ['string']);
        $resolver->addAllowedTypes('lang_path', ['string']);
        $resolver->addAllowedTypes('triggered_by', ['array']);
        $resolver->addAllowedTypes('ignore_keys', ['array']);
        $resolver->addAllowedTypes('check_duplicates', ['bool']);
        $resolver->addAllowedValues('auto_fix', [true, false, 'pre_commit', 'run']);
        $resolver->addAllowedValues('auto_stage', [true, false, 'pre_commit', 'run']);

        return ConfigOptionsResolver::fromClosure(
            static fn (array $options): array => $resolver->resolve($options)
        );
    }

    public function canRunInContext(ContextInterface $context): bool
    {
        return $context instanceof GitPreCommitContext || $context instanceof RunContext;
    }

    public function run(ContextInterface $context): TaskResultInterface
    {
        $config = $this->getConfig()->getOptions();
        $files = $this->getFiles($context, $config);

        if (0 === \count($files)) {
            return TaskResult::createSkipped($this, $context);
        }

        $parser = new LangFileParser();
        $langPath = $config['lang_path'];
        $baseLang = $config['base_lang'];
        $errors = [];

        // Check for duplicate keys
        if ($config['check_duplicates']) {
            $duplicates = $parser->findAllDuplicateKeys($langPath);

            foreach ($duplicates as $locale => $files) {
                foreach ($files as $fileName => $keys) {
                    $keyList = implode(', ', array_map(
                        fn (string $key, int $count) => "{$key} ({$count}x)",
                        array_keys($keys),
                        array_values($keys)
                    ));
                    $errors[] = "lang/{$locale}/{$fileName}.php has duplicate keys: {$keyList}";
                }
            }
        }

        // Check for missing keys
        $missing = $parser->findMissingKeys($langPath, $baseLang, $config['ignore_keys']);

        foreach ($missing as $locale => $files) {
            foreach ($files as $fileName => $keys) {
                $count = count($keys);
                $keyList = implode(', ', array_slice($keys, 0, 5));

                if ($count > 5) {
                    $keyList .= " ... and " . ($count - 5) . " more";
                }

                $errors[] = "lang/{$locale}/{$fileName}.php is missing {$count} keys: {$keyList}";
            }
        }

        if (empty($errors)) {
            return TaskResult::createPassed($this, $context);
        }

        $message = "Translation check failed!\n\n" . implode("\n", $errors);

        // Auto-fix mode: sync missing keys and stage files
        $contextName = self::CONTEXT_NAME[get_class($context)] ?? 'run';

        if (in_array($config['auto_fix'], [true, $contextName])) {
            return $this->fixAndReport($context, $config, $parser, $message);
        }

        return TaskResult::createFailed($this, $context, $message);
    }

    private function fixAndReport(
        ContextInterface $context,
        array $config,
        LangFileParser $parser,
        string $originalMessage
    ): TaskResultInterface {
        $added = $parser->syncMissingKeys($config['lang_path'], $config['base_lang']);

        if ($added === 0) {
            // Only duplicate errors remain, can't auto-fix those
            return TaskResult::createFailed($this, $context, $originalMessage);
        }

        $contextName = self::CONTEXT_NAME[get_class($context)] ?? 'run';

        // Auto-stage fixed files
        if (in_array($config['auto_stage'], [true, $contextName])) {
            $gitArgs = $this->processBuilder->createArgumentsForCommand('git');
            $gitArgs->add('add');
            $gitArgs->add($config['lang_path']);

            $process = $this->processBuilder->buildProcess($gitArgs);
            $process->run();

            if (!$process->isSuccessful()) {
                return TaskResult::createFailed(
                    $this,
                    $context,
                    "Fixed {$added} missing keys but failed to stage: " . $this->formatter->format($process)
                );
            }
        }

        return TaskResult::createPassed($this, $context);
    }

    private function getFiles(ContextInterface $context, array $config): FilesCollection
    {
        return $context->getFiles()->extensions($config['triggered_by']);
    }
}
