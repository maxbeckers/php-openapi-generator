# Contributing

**Found a Bug?**

**Any new Feature?**

Contributions are **welcome**!

Please read and understand the contribution guide before creating an issue or pull request.

## Etiquette

This project is open source, and as such, the maintainers give their free time to build and maintain the source code held within. They make the code freely available in the hope that it will be of use to other developers. It would be extremely unfair for them to suffer abuse or anger for their hard work.

Please be considerate towards maintainers when raising issues or presenting pull requests. Let's show the world that developers are civilized and selfless people.

It's the duty of the maintainer to ensure that all submissions to the project are of sufficient quality to benefit the project. Many developers have different skillsets, strengths, and weaknesses. Respect the maintainer's decision, and do not be upset or abusive if your submission is not used.

## Viability

When requesting or submitting new features, first consider whether it might be useful to others. Open source projects are used by many developers, who may have entirely different needs to your own. Think about whether or not your feature is likely to be used by other users of the project.

## Procedure

Before filing an issue:

- Attempt to replicate the problem, to ensure that it wasn't a coincidental incident.
- Check to make sure your feature suggestion isn't already present within the project.
- Check the pull requests tab to ensure that the bug doesn't have a fix in progress.
- Check the pull requests tab to ensure that the feature isn't already in progress.

Before submitting a pull request:

- Check the codebase to ensure that your feature doesn't already exist.
- Check the pull requests to ensure that another person hasn't already submitted the feature or fix.

## Requirements

If the project maintainer has any additional requirements, you will find them listed here.

- **We follow the [PSR Coding Standards](https://www.php-fig.org/psr/)**

- **Follow the project code style** - Build will check also, so run `composer cs`.

- **All tests are green** - Build will check also, so run `composer test`.

- **Real-world specifications** - The opt-in `composer corpus:download` and
  `composer check-corpus` commands exercise pinned GitHub, OpenAI and Adyen YAML inputs.
  Add `-- github`, `-- openai`, or `-- adyen` to select one input. Downloads
  are checked against the manifest SHA-256; `check-corpus` verifies cached
  inputs without fetching them. The manifest records revisions, licenses and
  support status.
  GitHub and OpenAI are currently expected to be rejected before generation:
  each server and client case must match its exact checked-in diagnostic
  snapshot under `tests/Corpus/expected`. Remaining gaps include some
  composition shapes and request/response representations. Adyen must
  generate with no diagnostics for server contracts and all client adapters.
  A changed diagnostic is a failure even when it reflects improved support;
  review it before updating expectations with
  `php tests/Corpus/run.php record-diagnostics github` or `openai`.
  Diagnostics are also written to `var/corpus/reports`.
  `composer check-corpus-upstream` compares pinned GitHub revisions with their
  current upstream commits without changing the manifest. The bounded
  `composer check-corpus-apis-guru` smoke check selects the first two OpenAPI
  3.x documents from a fixed, ten-spec APIs.guru allowlist. Pass a count such as
  `-- 5` or zero-based indexes such as `-- 0,3,5` to choose another selection.
  `composer check-corpus-apis-guru-all` runs the whole allowlist locally.
  These smoke checks render code in memory without writing or analysing it.
  `composer check-corpus-apis-guru-full` downloads current inputs for the whole
  allowlist, generates Guzzle clients in unique `var/corpus/runs/run-*`
  directories, and checks PHP syntax, PHPStan level 8, and isolated generated
  declaration autoloading without comparing
  pinned snapshots. Pass a count or indexes as above to limit the selection.
  Missing, invalid or unsuccessfully downloaded inputs are reported separately
  from generator and check failures (exit codes 2 and 1, respectively).
  APIs.guru and upstream
  checks use the network and can change as their sources change.
  Run directories created by the current invocation are removed on normal exit,
  including failures; forced termination may leave them behind. Reports,
  downloads and pre-existing runs are preserved. Pass
  `--retain-output` to `check-corpus`, `check-corpus-apis-guru-full`,
  `check-webhooks`, or `record-diagnostics` to keep generated output for debugging (for example,
  `composer check-corpus -- adyen --retain-output`). Upstream changes can affect results.
  Supported pinned corpus cases run the same syntax, PHPStan and autoload checks
  for server contracts and each client adapter.
  Run `php tests/Corpus/run.php check-webhooks github` and
  `php tests/Corpus/run.php check-webhooks openai` to verify typed provider and
  consumer webhook contracts from the pinned declarations. These manual checks
  require the corpus downloads and are not part of the CI workflow or ordinary builds.
  The pinned corpus workflow itself is manual-only.
  The local `corpus-stress.yaml` fixture exercises declared examples through
  generated models, all client adapters, and Symfony and Laravel controllers,
  including composition, PATCH presence, and multipart uploads.

- **Add tests!** - Your patch won't be accepted if it doesn't have tests.

- **Document any change in behaviour** - Make sure the `README.md` and any other relevant documentation are kept up-to-date.

- **Consider our release cycle** - We try to follow [Semantic Versioning](https://semver.org/). Randomly breaking public APIs is not an option.

- **One pull request per feature** - If you want to do more than one thing, send multiple pull requests.

- **Send coherent history** - Make sure each individual commit in your pull request is meaningful. If you had to make multiple intermediate commits while developing, please [squash them](https://www.git-scm.com/book/en/v2/Git-Tools-Rewriting-History#Changing-Multiple-Commit-Messages) before submitting.

**Happy coding**!
