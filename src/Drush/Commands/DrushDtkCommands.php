<?php

declare(strict_types=1);

namespace Drupal\drush_dtk\Drush\Commands;

use Consolidation\AnnotatedCommand\AnnotationData;
use Consolidation\AnnotatedCommand\CommandData;
use Consolidation\AnnotatedCommand\Hooks\HookManager;
use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Drush DTK: token-saving output defaults for common Drush commands.
 *
 * Each supported command gets an INITIALIZE hook that, when the user has not
 * chosen their own output, selects a compact set of fields and forces CSV to
 * strip the wide ASCII table chrome. Adding "--no-ai-compress" to any command,
 * or passing "--field"/"--fields" explicitly, disables this.
 */
class DrushDtkCommands extends DrushCommands {

  /**
   * Registers the global "--no-ai-compress" opt-out flag on every command.
   *
   * Adding "--no-ai-compress" to any Drush command disables all Drush DTK
   * compression for that invocation, returning the command's native output.
   *
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Hook(type: HookManager::OPTION_HOOK, target: '*')]
  #[CLI\Option(name: 'no-ai-compress', description: 'Disable Drush DTK output compression for this command.')]
  public function optionsetNoAiCompress($options = ['no-ai-compress' => FALSE]): void {
  }

  /**
   * Applies compact field + CSV defaults, unless the user opted out.
   *
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   The command input.
   * @param string|null $fields
   *   A comma-separated field list to set as the default, or NULL to leave the
   *   command's own default fields in place (and only force the format).
   * @param string $nativeFormat
   *   The command's native default format. CSV is forced only while the format
   *   still equals this, i.e. the user has not chosen a different format.
   */
  protected function compress(InputInterface $input, ?string $fields, string $nativeFormat = 'table'): void {
    if ($this->skip($input)) {
      return;
    }
    if ($fields !== NULL) {
      $input->setOption('fields', $fields);
    }
    if ($input->hasOption('format') && $input->getOption('format') === $nativeFormat) {
      $input->setOption('format', 'csv');
    }
  }

  /**
   * Whether Drush DTK should leave a command's output untouched.
   *
   * True when the user passed "--no-ai-compress" or chose their own output
   * fields via "--field"/"--fields".
   *
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   The command input.
   *
   * @return bool
   *   TRUE to skip compression.
   */
  protected function skip(InputInterface $input): bool {
    if ($input->hasOption('no-ai-compress') && $input->getOption('no-ai-compress')) {
      return TRUE;
    }
    return ($input->hasOption('field') && !empty($input->getOption('field')))
      || ($input->hasOption('fields') && !empty($input->getOption('fields')));
  }

  /**
   * pm:list — compact module list.
   *
   * Filtering to a single status makes the status column redundant, so we show
   * only "name"; otherwise we show "name,status".
   */
  #[CLI\Hook(type: HookManager::INITIALIZE, target: 'pm:list')]
  public function initPmList(InputInterface $input, AnnotationData $annotationData): void {
    $status = $input->hasOption('status') ? $input->getOption('status') : NULL;
    $fields = ($status === 'enabled' || $status === 'disabled') ? 'name' : 'name,status';
    $this->compress($input, $fields);
  }

  /**
   * Maps config:status' verbose state strings to single tokens.
   */
  protected const CONFIG_STATE_TOKENS = [
    'Only in DB' => 'only_db',
    'Different' => 'different',
    'Only in sync dir' => 'only_sync',
  ];

  /**
   * core:requirements — only actionable rows, title + severity.
   *
   * Also defaults "--severity" to 1 (warnings and errors) so the many "OK"
   * rows are dropped, unless the user set their own severity threshold.
   */
  #[CLI\Hook(type: HookManager::INITIALIZE, target: 'core:requirements')]
  public function initCoreRequirements(InputInterface $input, AnnotationData $annotationData): void {
    if ($input->hasOption('no-ai-compress') && $input->getOption('no-ai-compress')) {
      return;
    }
    if ($input->hasOption('severity') && (int) $input->getOption('severity') < 0) {
      $input->setOption('severity', '1');
    }
    $this->compress($input, 'title,severity');
  }

  /**
   * config:status — keep the default name/state columns, just drop the chrome.
   */
  #[CLI\Hook(type: HookManager::INITIALIZE, target: 'config:status')]
  public function initConfigStatus(InputInterface $input, AnnotationData $annotationData): void {
    $this->compress($input, NULL);
  }

  /**
   * config:status — collapse each verbose state string to a single token.
   *
   * "Only in DB" -> only_db, "Different" -> different,
   * "Only in sync dir" -> only_sync. Runs after the command (so the "--state"
   * filter, which matches the original strings, is unaffected) and is skipped
   * entirely under "--no-ai-compress" or an explicit field selection.
   *
   * @param mixed $result
   *   The command result (a RowsOfFields for config:status).
   * @param \Consolidation\AnnotatedCommand\CommandData $commandData
   *   The command data, including input.
   *
   * @return mixed
   *   The (possibly altered) result.
   */
  #[CLI\Hook(type: HookManager::ALTER_RESULT, target: 'config:status')]
  public function alterConfigStatus($result, CommandData $commandData) {
    if (!$result instanceof RowsOfFields || $this->skip($commandData->input())) {
      return $result;
    }
    foreach ($result as $key => $row) {
      if (isset($row['state'], self::CONFIG_STATE_TOKENS[$row['state']])) {
        $row['state'] = self::CONFIG_STATE_TOKENS[$row['state']];
        $result[$key] = $row;
      }
    }
    return $result;
  }

  /**
   * views:list — machine name + status.
   */
  #[CLI\Hook(type: HookManager::INITIALIZE, target: 'views:list')]
  public function initViewsList(InputInterface $input, AnnotationData $annotationData): void {
    $this->compress($input, 'machine-name,status');
  }

  /**
   * watchdog:show — type + severity + message.
   */
  #[CLI\Hook(type: HookManager::INITIALIZE, target: 'watchdog:show')]
  public function initWatchdogShow(InputInterface $input, AnnotationData $annotationData): void {
    $this->compress($input, 'type,severity,message');
  }

  /**
   * role:list — role id + label. Note: this command defaults to YAML.
   */
  #[CLI\Hook(type: HookManager::INITIALIZE, target: 'role:list')]
  public function initRoleList(InputInterface $input, AnnotationData $annotationData): void {
    $this->compress($input, 'rid,label', 'yaml');
  }

  /**
   * queue:list — keep the default fields, just drop the chrome.
   */
  #[CLI\Hook(type: HookManager::INITIALIZE, target: 'queue:list')]
  public function initQueueList(InputInterface $input, AnnotationData $annotationData): void {
    $this->compress($input, NULL);
  }

  /**
   * migrate:status — keep the default fields, just drop the chrome.
   */
  #[CLI\Hook(type: HookManager::INITIALIZE, target: 'migrate:status')]
  public function initMigrateStatus(InputInterface $input, AnnotationData $annotationData): void {
    $this->compress($input, NULL);
  }

  /**
   * field:info — keep the default fields, just drop the chrome.
   */
  #[CLI\Hook(type: HookManager::INITIALIZE, target: 'field:info')]
  public function initFieldInfo(InputInterface $input, AnnotationData $annotationData): void {
    $this->compress($input, NULL);
  }

}
