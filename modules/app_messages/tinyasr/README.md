Speech to text for `app_messages`: a small program on [tinyasr](https://github.com/dkaraush/tinyasr) (Apache-2.0, `LICENSE`), commit `388ffb2e`, with [Silero VAD](https://github.com/snakers4/silero-vad) inside (MIT, `SILERO_VAD_LICENSE.txt`).

The programs are in the release [tinyasr-1](https://github.com/artt652/majordomo-messages/releases/tag/tinyasr-1), the module downloads the one it needs. `tinyasr-x64.gz`, `tinyasr-arm64.gz` are static (musl) and run on any Linux, old ones too. Build:

```
curl -L https://github.com/dkaraush/tinyasr/raw/388ffb2eb7d3ba39d9c6b39272f2d6a47b1dc454/models/silero_vad.onnx.gz | gunzip > silero_vad.onnx
cargo build --release --target x86_64-unknown-linux-musl
CARGO_TARGET_AARCH64_UNKNOWN_LINUX_MUSL_LINKER=rust-lld cargo build --release --target aarch64-unknown-linux-musl
```

Run: `tinyasr MODEL.tzf ru FILE.wav` (16 kHz, mono, 16 bit), the text goes to stdout.
