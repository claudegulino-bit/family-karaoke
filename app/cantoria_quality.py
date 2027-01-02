#!/usr/bin/env python3
"""Cantoria quality scores for a Mac's own songs: speed, pitch and sound, each out of 10. READ-ONLY - no song is ever changed.
Started quietly by the Cantoria page. Songs the published update already has scores for are skipped; the newest songs are measured first.
Results go to song_scores_local.json next to this file."""
import fcntl, hashlib, json, os, re, shutil, subprocess, sys, time, unicodedata

HERE = os.path.dirname(os.path.abspath(__file__))
VENV = os.path.join(HERE, "quality", ".venv")
OUT = os.path.join(HERE, "song_scores_local.json")
BETTER = os.path.join(HERE, "song_candidates.json")     # choices found for weak songs; nothing is downloaded
PAUSE_S = 8                                              # between two searches
os.environ["PATH"] = os.environ.get("PATH", "/usr/bin:/bin") + ":/opt/homebrew/bin:/usr/local/bin"


def ensure_numpy():
    """numpy is the one thing this needs beyond ffmpeg; it is installed once, into Cantoria's own folder."""
    try:
        import numpy  # noqa: F401
        return
    except ImportError:
        pass
    py = os.path.join(VENV, "bin", "python")
    if os.path.abspath(sys.prefix) == os.path.abspath(VENV): sys.exit("numpy did not install")
    if not os.path.exists(py) or subprocess.run([py, "-c", "import numpy"], capture_output=True).returncode != 0:
        shutil.rmtree(VENV, ignore_errors=True)
        subprocess.run([sys.executable, "-m", "venv", VENV], check=True)
        subprocess.run([py, "-m", "pip", "install", "-q", "numpy"], check=True)
    os.execv(py, [py, os.path.abspath(__file__)] + sys.argv[1:])


def nfc(s): return unicodedata.normalize("NFC", s)


TH = {
    "length_gap_s": 0.5,          # SPEED : sound and picture differ by more than this
    "youtube_pct": 1.0,           # SPEED : file length differs from the YouTube original by more than this %
    "tuning_off_cents": 25,       # PITCH : farther than this from standard tuning (100 cents = 1 semitone; a song sped up by x % is off by ~17x cents)
    "tuning_min_conf": 0.30,      # PITCH : only trust a tuning reading at least this confident
    "drift_cents": 12,            # PITCH : tuning differs by more than this between two parts of the song
    "clip_pct": 2.0,              # SOUND : % of samples pinned at full scale = distorted at the source (counted on each channel as it is; the typical song has none)
    "clip_pct_severe": 4.0,
    "bandwidth_hz": 10000,         # SOUND : the highest frequency that still carries sound (60 dB below the mid-range) is lower than this = dull / thin
    "bitrate_kbps": 70,           # SOUND : audio bit rate this low or lower
    "dropout_s": 8.0,             # SOUND : TRUE silence (below -70 dBFS) this long in the middle of the song
}


np = None


def pcm(path, sr, start=None, dur=None):
    cmd = ["ffmpeg", "-v", "error"]
    if start is not None: cmd += ["-ss", str(start)]
    if dur is not None: cmd += ["-t", str(dur)]
    cmd += ["-i", path, "-vn", "-ac", "1", "-ar", str(sr), "-f", "f32le", "-"]
    return np.frombuffer(subprocess.run(cmd, capture_output=True).stdout, dtype=np.float32)


def tuning_cents(x, sr):
    """Overall tuning offset vs A=440 in cents (-50..+50) and confidence 0..1, from spectral peaks."""
    N, H = 4096, 2048
    if len(x) < N * 4: return None, 0.0
    win = np.hanning(N); freqs = np.fft.rfftfreq(N, 1 / sr)
    lo, hi = np.searchsorted(freqs, 120), np.searchsorted(freqs, 2000)
    re_, im_ = 0.0, 0.0; wsum = 0.0
    for s in range(0, len(x) - N, H):
        mag = np.abs(np.fft.rfft(x[s:s + N] * win))[lo:hi]
        if mag.max() < 1e-4: continue
        pk = np.where((mag[1:-1] > mag[:-2]) & (mag[1:-1] > mag[2:]) & (mag[1:-1] > 0.15 * mag.max()))[0] + 1
        for k in pk:
            a, b, c = np.log(mag[k - 1] + 1e-12), np.log(mag[k] + 1e-12), np.log(mag[k + 1] + 1e-12)
            d = 0.5 * (a - c) / (a - 2 * b + c) if (a - 2 * b + c) != 0 else 0.0     # parabolic interpolation
            f = freqs[lo + k] + d * (freqs[1] - freqs[0])
            if f <= 0: continue
            cents = 1200 * np.log2(f / 440.0)
            th = 2 * np.pi * (cents % 100.0) / 100.0
            w = mag[k]
            re_ += w * np.cos(th); im_ += w * np.sin(th); wsum += w
    if wsum == 0: return None, 0.0
    R = float(np.hypot(re_, im_) / wsum)
    off = float(np.arctan2(im_, re_) / (2 * np.pi) * 100.0)
    return off, R


def dense_tuning(path, dur):
    """steadiness of the pitch through the whole song: tuning read at ten places (12 s each). -> [[cents, confidence], ...]"""
    out = []
    for i in range(10):
        st = max(0.0, min(dur * (0.06 + 0.088 * i) - 6, dur - 13))
        x = pcm(path, 22050, st, 12)
        off, conf = tuning_cents(x, 22050) if len(x) else (None, 0.0)
        out.append([None if off is None else round(float(off), 1), round(float(conf), 2)])
    return out


def steadiness(rec):
    """how far the tuning wanders through the song, in cents (None = cannot tell). Uses the ten-place reading when there is one, else the three-place one.
    Measured on the circle (tuning wraps at +-50 cents) as the range between the 10th and 90th percentile of the readings, plus any steady rise or fall from the start to the end."""
    t = [x for x in (rec.get("tuning_dense") or rec.get("tuning") or []) if x[0] is not None and x[1] >= TH["tuning_min_conf"]]
    if len(t) < 3: return None
    ang = np.array([x[0] for x in t]) * 2 * np.pi / 100.0
    mean = np.angle(np.exp(1j * ang).mean())                                  # circular mean
    dev = (((ang - mean) + np.pi) % (2 * np.pi) - np.pi) * 100.0 / (2 * np.pi)  # each reading's distance from the mean, in cents
    rng = float(np.percentile(dev, 90) - np.percentile(dev, 10))
    k = max(1, len(dev) // 3); trend = abs(float(dev[-k:].mean() - dev[:k].mean()))
    return round(max(rng, trend), 1)


def clip_percent(path):
    """share of samples pinned at full scale, counted on the file's OWN channels. Never mix to mono for this: ffmpeg's mono mix adds the two
    channels at 0.707 each, about 3 dB louder than either one, which inflated the figure several times over (found 2026-12-27)."""
    cmd = ["ffmpeg", "-v", "error", "-i", path, "-vn", "-map", "0:a:0", "-ar", "44100", "-f", "f32le", "-"]
    y = np.frombuffer(subprocess.run(cmd, capture_output=True).stdout, dtype=np.float32)
    return round(100.0 * float((np.abs(y) >= 0.99).sum()) / len(y), 3) if len(y) else None


def measure_one(f, base):
    p = os.path.join(base, f); st = os.stat(p); rec = {"file": nfc(f), "size": st.st_size, "mtime": int(st.st_mtime)}
    r = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "stream=codec_type,codec_name,duration,r_frame_rate,sample_rate,channels,bit_rate:format=duration",
                        "-of", "json", p], capture_output=True, text=True)
    try: j = json.loads(r.stdout)
    except Exception: rec["error"] = "unreadable"; return rec
    v = [s for s in j["streams"] if s["codec_type"] == "video"]; a = [s for s in j["streams"] if s["codec_type"] == "audio"]
    fd = float(j["format"]["duration"]); rec["duration"] = round(fd, 2); rec["vcodec"] = v[0]["codec_name"] if v else None; rec["has_audio"] = bool(a)
    if v and a: rec["av_gap"] = round(float(v[0].get("duration") or fd) - float(a[0].get("duration") or fd), 2)
    if not a: return rec
    rec["channels"] = int(a[0].get("channels") or 0); rec["abitrate"] = int(a[0].get("bit_rate") or 0) // 1000
    # --- PITCH: tuning in three parts of the song (25 %, 50 %, 75 %), 30 s each
    tun = []
    for frac in (0.25, 0.50, 0.75):
        start = max(0.0, min(fd * frac - 15, fd - 32))
        x = pcm(p, 22050, start, 30)
        off, conf = tuning_cents(x, 22050) if len(x) else (None, 0.0)
        tun.append([None if off is None else round(off, 1), round(float(conf), 2)])
    rec["tuning"] = tun
    rec["tuning_dense"] = dense_tuning(p, fd)
    # --- SOUND: one full decode at 44.1 kHz mono: clipping, bandwidth, dropouts
    x = pcm(p, 44100)
    if len(x) < 44100 * 5: rec["too_short"] = True; return rec
    rec["clip_pct"] = clip_percent(p)
    mid = x[len(x) // 2 - 44100 * 10: len(x) // 2 + 44100 * 10]
    if len(mid) >= 8192:
        N = 8192; k = len(mid) // N
        P = (np.abs(np.fft.rfft(mid[:k * N].reshape(k, N) * np.hanning(N), axis=1)) ** 2).mean(0); fr = np.fft.rfftfreq(N, 1 / 44100)
        Pdb = 10 * np.log10(P + 1e-18); ref = Pdb[(fr >= 1000) & (fr <= 3000)].mean()
        sm = np.convolve(Pdb, np.ones(9) / 9, "same"); live = np.where((fr > 3000) & (sm > ref - 60))[0]
        rec["bandwidth_hz"] = int(fr[live[-1]]) if len(live) else 3000
    hop = 4410; nb = len(x) // hop; env = np.sqrt((x[:nb * hop].reshape(nb, hop) ** 2).mean(1)) if nb > 0 else np.array([1.0])
    quiet = env < 0.0003; live = np.where(~quiet)[0]                              # silence BEFORE the first sound or AFTER the last is not a dropout: only silence between the music counts
    run = best = 0
    if len(live):
        for q in quiet[live[0]:live[-1] + 1]:
            run = run + 1 if q else 0; best = max(best, run)
    rec["longest_quiet_s"] = round(best / 10.0, 1)
    return rec


def scores_for(rec, yt):
    """[speed, pitch, sound, speed_is_firm, all reasons, [three reasons]]; None where it cannot be measured."""
    if rec.get("error") or not rec.get("has_audio"):
        m = "file cannot be read or has no sound"; return [0, 0, 0, False, m, [m, m, m]]
    ws, wp, wo = [], [], []                                                  # reasons for speed, pitch, sound
    # SPEED
    sp = None; firm = False
    g = rec.get("av_gap")
    if g is not None:
        sp = 10.0 - max(0.0, abs(g) - 0.5) * 1.5
        if abs(g) > 0.5: ws.append(f"the sound and the picture differ in length by {abs(g):.1f} s")
    if yt and yt.get("status") in ("OK", "DIFFERENT") and yt.get("file_s") and (yt.get("youtube_s") or yt.get("speed_pct_off") is not None):
        firm = True; pct = yt["speed_pct_off"] if yt.get("speed_pct_off") is not None else abs(yt["file_s"] - yt["youtube_s"]) / yt["youtube_s"] * 100.0
        y = 10.0 - max(0.0, pct - 0.5) * 2.0
        if pct > 0.5: ws.append(f"compared with the YouTube original it runs {pct:.1f} % off in speed")
        sp = y if sp is None else min(sp, y)
    pt = None; sd = steadiness(rec)
    if sd is not None:
        pt = 10.0 - max(0.0, sd - 4.0) / 1.5
        if sd > 4.0: wp.append(f"the pitch wanders by about {sd:.0f} cents from one part of the song to another (a steady song stays under 4)")
    # a song that sits a constant distance from standard tuning is steady, but that distance is the sign of a changed SPEED (about 17 cents per 1 %): it counts against SPEED
    # unless the song was compared with its YouTube original (then the measured speed is used instead)
    if not firm:
        t = [x for x in rec.get("tuning", []) if x[0] is not None and x[1] >= TH["tuning_min_conf"]]
        if t:
            med = float(np.median([x[0] for x in t])); pct = abs(med) / 17.0
            if pct > 0.5:
                y = 10.0 - (pct - 0.5) * 2.0; sp = y if sp is None else min(sp, y)
                ws.append(f"it sits {abs(med):.0f} cents {'above' if med > 0 else 'below'} standard tuning, which can mean the speed was changed by about {pct:.1f} %")
    # SOUND
    so = 10.0; cp = rec.get("clip_pct")
    if cp is not None and cp >= 0.3: so -= min(7.0, 1.2 + 1.2 * cp); wo.append(f"distorted at the source: {cp:.1f} % of the sound is pinned at full scale (most songs have almost none)")
    bw = rec.get("bandwidth_hz")
    if bw is not None and bw < TH["bandwidth_hz"]: so -= min(3.0, (TH["bandwidth_hz"] - bw) / 1500.0); wo.append(f"dull sound: nothing above {bw/1000:.1f} kHz")
    ab = rec.get("abitrate")
    if ab and ab <= TH["bitrate_kbps"]: so -= 2.0; wo.append(f"low audio quality ({ab} kbps)")
    elif ab and ab < 96: so -= 1.0; wo.append(f"modest audio quality ({ab} kbps; most songs are about 128)")
    if rec.get("longest_quiet_s", 0) >= TH["dropout_s"]: so -= 3.0; wo.append(f"{rec['longest_quiet_s']:.0f} seconds of silence in the middle")
    if rec.get("too_short"): so -= 3.0; wo.append("very short")
    f = lambda v: None if v is None else int(max(0, min(10, round(v))))
    out = [f(sp), f(pt), f(so)]
    texts = ["; ".join(x)[:200] for x in (ws, wp, wo)]
    for k in range(3):                                                      # a score below 10 must never be left unexplained
        if out[k] is not None and out[k] < 10 and not texts[k]: texts[k] = "a small deduction, below the level that is worth a separate note"
        if out[k] == 10: texts[k] = ""
    return out + [firm, "; ".join(t for t in texts if t)[:240], texts]


def weak(sc): return any(v is not None and v < 8 for v in sc[:3])


def find_better(name, ytdlp):
    """Up to three YouTube choices for a weak song, of a similar length. Search only."""
    stem = os.path.splitext(name)[0]
    q = " ".join(re.sub(r"[\(\[][^\)\]]*[\)\]]", " ", stem).replace("_", " ").split())
    q = re.sub(r"\s+CSG\b.*$", "", q)
    q += " lyrics" if re.search(r"lyrics|testo", stem, re.I) else " karaoke"
    r = subprocess.run([ytdlp, "--no-warnings", "--flat-playlist", "--skip-download",
                        "--print", "%(id)s\t%(title)s\t%(duration)s\t%(channel)s\t%(view_count)s", "ytsearch10:" + q],
                       capture_output=True, text=True, timeout=120)
    if r.returncode != 0: return None
    plain = lambda t: re.sub(r"[^a-z0-9]+", " ", unicodedata.normalize("NFD", t).encode("ascii", "ignore").decode().lower()).split()
    words = [w for w in plain(q) if len(w) > 2 and w not in ("karaoke", "lyrics", "testo", "version", "versione")]
    return words, [l.split("\t") for l in r.stdout.splitlines() if l.count("\t") == 4]


def pick(words, rows, length):
    plain = lambda t: re.sub(r"[^a-z0-9]+", " ", unicodedata.normalize("NFD", t).encode("ascii", "ignore").decode().lower()).split()
    out = []
    for vid, title, dur, chan, views in rows:
        try: d = float(dur)
        except ValueError: continue
        if length and abs(d - length) > 0.25 * length: continue
        have = set(plain(title))
        if words and sum(w in have for w in words) * 2 < len(words): continue
        out.append({"url": "https://www.youtube.com/watch?v=" + vid, "title": title, "chan": chan, "views": int(views) if views.isdigit() else 0,
                    "len": "%d:%02d" % (int(d) // 60, int(d) % 60), "thumb": "https://i.ytimg.com/vi/%s/mqdefault.jpg" % vid})
        if len(out) == 3: break
    return out


def search_weak(songs, store):
    ytdlp = shutil.which("yt-dlp")
    if not ytdlp: return
    try: found = json.load(open(BETTER))
    except Exception: found = {}
    for name, e in sorted(store.items(), key=lambda kv: -kv[1]["mtime"]):
        if not weak(e["s"]) or (name in found and found[name].get("size") == e["size"]): continue
        path = os.path.join(songs, name)
        if not os.path.isfile(path): continue
        try:
            got = find_better(name, ytdlp)
            if got is None: return                  # no network or YouTube refused: try again another time
            dur = subprocess.run(["ffprobe", "-v", "error", "-show_entries", "format=duration", "-of", "csv=p=0", path], capture_output=True, text=True).stdout.strip()
            hits = pick(got[0], got[1], float(dur) if dur else 0)
        except Exception: continue
        found[name] = {"size": e["size"], "hits": hits}
        with open(BETTER + ".tmp", "w") as w: json.dump(found, w, ensure_ascii=False)
        os.replace(BETTER + ".tmp", BETTER)
        time.sleep(PAUSE_S)


def main():
    cfg = json.load(open(os.path.join(HERE, "karaoke_standalone.json")))
    songs = cfg.get("songs_folder") or ""
    if not os.path.isdir(songs) or not shutil.which("ffmpeg"): return
    lock = open(os.path.join(HERE, "song_quality.lock"), "w")
    try: fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError: return                      # already measuring
    try: published = json.load(open(os.path.join(HERE, "song_scores.json")))
    except Exception: published = {}
    try: store = json.load(open(OUT))
    except Exception: store = {}
    def known(n): return any(hashlib.sha1(x.encode()).hexdigest()[:16] in published for x in (n, nfc(n)))
    todo = []
    for f in os.listdir(songs):
        if not f.lower().endswith(".mp4") or f.startswith(".") or known(f): continue
        st = os.stat(os.path.join(songs, f)); e = store.get(nfc(f))
        if not e or e["size"] != st.st_size or e["mtime"] != int(st.st_mtime): todo.append((st.st_mtime, f, st.st_size))
    os.nice(10)
    if not todo: return search_weak(songs, store)
    ensure_numpy()
    global np
    import numpy as np
    for mtime, f, size in sorted(todo, reverse=True):
        while subprocess.run(["pgrep", "-x", "mpv"], capture_output=True).returncode == 0: time.sleep(20)   # never while a song is playing
        try: sc = scores_for(measure_one(f, songs), None)
        except Exception: sc = [None, None, None, False, "could not be measured", ["", "", ""]]
        store[nfc(f)] = {"size": size, "mtime": int(mtime), "s": sc}
        with open(OUT + ".tmp", "w") as w: json.dump(store, w, ensure_ascii=False)
        os.replace(OUT + ".tmp", OUT)
    search_weak(songs, store)


if __name__ == "__main__":
    main()
