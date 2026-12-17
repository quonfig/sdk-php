# Changelog

## Unreleased (0.1.0, not yet published)

Nothing has been published to Packagist yet, so these renames break no
installed caller. They align the public API with sdk-node and sdk-ruby
(cross-SDK parity review, `project/plans/2026-12-16-new-sdk-parity-review.md`
in the Quonfig monorepo).

### Added before the first release

- Dev context, as in sdk-go, sdk-node, sdk-ruby, sdk-python and sdk-net:
  where `qfg login` wrote `~/.quonfig/tokens.json`, `quonfig-user.email` is
  added to the global context. On by default; turn it off with the
  `enableQuonfigUserContext` option or `QUONFIG_DEV_CONTEXT=false`.

### Changed before the first release

- `featureIsOn()` is now `isEnabled()`, and `ready()` is now `isReady()`.
- `shouldLog()` takes either `configKey:` or `loggerPath:` (named arguments,
  as sdk-node and sdk-python). `shouldLogPath()` is removed.
- The `dataDir` option is now `datadir`.
- The `telemetry` option is replaced by `collectEvaluationSummaries` and
  `contextUploadMode`, as in sdk-node. Set both off for no telemetry.
- Exceptions under `Quonfig\Exception\` use sdk-ruby's names:
  `MissingDefaultError`, `TypeMismatchError`, `EnvVarParseError`,
  `MissingEnvVarError`, `DecryptionError`, `InitializationError`,
  `InitializationTimeoutError`, `MissingEnvironmentError` and
  `InvalidEnvironmentError`. `QuonfigException` is still the base class.
- The constructor throws `InvalidSdkKeyError` when there is no SDK key and no
  `datadir`.
- Duration options (`initTimeout`, `snapshotTtl`) take an integer number of
  milliseconds.

### Removed before the first release

- The `storePath`, `lockWait` and `staleWarnAfter` options. The snapshot store
  (APCu, else a private file under the system temp directory) and the refresh
  lock wait are internal. There is no staleness WARN, as in every other SDK:
  monitor `lastSuccessfulRefresh()` instead.
