# Bundling local references

```shell
vendor/bin/openapi-tools bundle openapi.yaml openapi-bundle.json
```

The command embeds reachable local documents and rewrites references into a
standalone JSON file. Shared and recursive targets remain references; source
locations are recorded in `x-openapi-generator-bundle.documents`. Other tools
must support JSON Pointers into extensions to consume the result.

- Input references must stay within the input directory and use empty or JSON
  Pointer fragments. Remote references, anchors and missing targets are rejected.
- Schema identity and dynamic reference keywords, OpenAPI `$self` and example
  `externalValue` are rejected in reachable reference-bearing contexts.
- Recursive schemas or discriminator targets outside `components.schemas`
  need a direct root schema alias before the generator can use them.
- Local Link `operationRef` and supported discriminator mappings are rewritten,
  but bundling does not imply generator support for those features.
- Supported YAML aliases and merges are expanded; ambiguous or cyclic forms
  are rejected.

The `.json` output must not already exist. No network access is performed.
The command does not perform full OpenAPI or JSON Schema validation; validate
the result separately. An I/O error can leave a partial output file.

Bundling is provided by `maxbeckers/php-openapi-tools`, a generator dependency,
and adds no dependency to generated PHP.
