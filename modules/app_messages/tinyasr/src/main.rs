// Speech to text for the MajorDoMo module app_messages, on github.com/dkaraush/tinyasr (Apache-2.0).
// tinyasr-mjd MODEL.tzf LANG FILE.wav [THREADS]: WAV of 16 kHz, mono, 16 bit; the text goes to stdout.
use std::process::exit;
use tinyasr::{DEFAULT_BEAM, Files, Models, Transcription, Word};

static VAD: &[u8] = include_bytes!("../silero_vad.onnx");

fn fail(code: i32, text: impl std::fmt::Display) -> ! {
    eprintln!("{text}");
    exit(code)
}

fn samples(path: &str) -> Result<Vec<f32>, String> {
    let b = std::fs::read(path).map_err(|e| e.to_string())?;
    if b.len() < 44 || &b[..4] != b"RIFF" || &b[8..12] != b"WAVE" {
        return Err("not a WAV".into());
    }
    let (mut at, mut good) = (12usize, false);
    while at + 8 <= b.len() {
        let size = u32::from_le_bytes([b[at + 4], b[at + 5], b[at + 6], b[at + 7]]) as usize;
        let from = at + 8;
        let to = from.saturating_add(size).min(b.len());
        let d = &b[from..to];
        if &b[at..at + 4] == b"fmt " && d.len() >= 16 {
            let u = |i: usize| u16::from_le_bytes([d[i], d[i + 1]]);
            good = u(0) == 1 && u(2) == 1 && u32::from_le_bytes([d[4], d[5], d[6], d[7]]) == 16000 && u(14) == 16;
        }
        if &b[at..at + 4] == b"data" {
            if !good {
                return Err("needs PCM of 16 kHz, mono, 16 bit".into());
            }
            return Ok(d.chunks_exact(2).map(|s| i16::from_le_bytes([s[0], s[1]]) as f32 / 32768.0).collect());
        }
        at = from.saturating_add(size).saturating_add(size & 1);
    }
    Err("no sound in the WAV".into())
}

fn main() {
    let a: Vec<String> = std::env::args().collect();
    if a.len() == 2 && a[1] == "--version" {
        println!("tinyasr-mjd {} tinyasr {}", env!("CARGO_PKG_VERSION"), tinyasr::version());
        return;
    }
    if a.len() < 4 {
        fail(2, "tinyasr-mjd MODEL.tzf LANG FILE.wav [THREADS]");
    }
    let cores = std::thread::available_parallelism().map_or(1, |n| n.get());
    let threads = a.get(4).and_then(|t| t.parse().ok()).unwrap_or(cores.min(4));
    let pcm = samples(&a[3]).unwrap_or_else(|e| fail(3, e));
    let model = std::fs::read(&a[1]).unwrap_or_else(|e| fail(4, e));
    let mut models = Models::load(Files { asr: &model, vad: VAD }).unwrap_or_else(|e| fail(4, e));
    drop(model);
    models.set_threads(threads);
    let mut t = Transcription::new(&models, &a[2], DEFAULT_BEAM).unwrap_or_else(|e| fail(5, e));
    t.push(&pcm);
    t.finish();
    let mut text = String::new();
    while let Some(words) = t.next() {
        for Word { text: w, join, .. } in &words {
            if !text.is_empty() && !join {
                text.push(' ');
            }
            text.push_str(w);
        }
    }
    println!("{}", text.trim());
}
