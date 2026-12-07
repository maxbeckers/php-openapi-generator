# Applying overlays

```shell
vendor/bin/openapi-tools overlay openapi.yaml openapi-overlaid.json --overlay first.yaml --overlay second.json
```

The command applies a subset of Overlay 1.0.x, 1.1.x and 1.2.x to a YAML or
JSON document. Overlays and actions run in argument order. The JSON output must
not already exist and must be in the input directory. Configure the generator
to use it separately.

- Targets use RFC 9535 JSONPath; an unmatched target is a no-op.
- Object updates merge recursively. Array updates append in 1.0 and
  concatenate array updates in 1.1/1.2. Later versions also support primitive
  targets and `copy`; 1.2 supports reusable actions.
- References are not resolved or rewritten. Check document identity and
  relative references before using the output. Supported `extends` identities
  must match the input; remote identities are compared, never fetched.
- Supported YAML aliases and merges are expanded; ambiguous or cyclic forms
  are rejected.

This is not full Overlay or OpenAPI validation; validate the result separately.
The CLI does not write output when an action fails, but an I/O failure can
leave a partial file. The library API mutates its input and may leave it
partially modified on failure.

Overlays are provided by `maxbeckers/php-openapi-tools`, a generator dependency,
and add no dependency to generated PHP.
