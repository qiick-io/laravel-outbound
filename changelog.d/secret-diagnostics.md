### Security

- Redact outbound HTTP and webhook credentials, signing material and private request data in native dumps, Symfony VarDumper and JSON. Use model references for PHP serialization of secret-bearing webhook models. Raw inspection of public wire properties still exposes their values.
