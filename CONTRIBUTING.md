# Contributing

Before opening an issue or pull request, check for existing reports or work.
Include a minimal reproduction for bugs and describe the use case for features.
Be considerate of contributors and maintainers.

For pull requests:

- Keep changes focused and follow the existing code style and PSR standards.
- Add tests and update documentation for behavior changes.
- Preserve public API compatibility and follow [Semantic Versioning](https://semver.org/).
- Run `composer test`, `composer cs` and `composer check-complexity` (file ≤ 500 lines, method ≤ 60 lines, ≤ 5 parameters; existing offenders are listed in `tests/Quality/complexity-allow-list.json` and may only shrink).

Optional compatibility checks use real-world specifications:

```bash
composer corpus:download
composer check-corpus
```

These checks use pinned inputs and do not establish compatibility with live
APIs. See `tests/Corpus/run.php` and Composer scripts for other checks and options.
