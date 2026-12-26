#!/bin/bash
# Set up this computer's Cantoria on an iPhone. Double-click it once. Safe to run again.
# It serves one page (phone.php) from this folder and shows a square for the iPhone camera.
set -u
DEST="$(cd "$(dirname "$0")" && pwd)"
PORT="${CANTORIA_PHONE_PORT:-8890}"
LABEL="${CANTORIA_PHONE_LABEL:-com.familykaraoke.phone}"
TEST="${CANTORIA_PHONE_TEST:-}"
HTTPS="${CANTORIA_PHONE_HTTPS:-443}"   # another number puts a second copy beside a first one
say() { printf '\n%s\n' "$1"; }
stop() { say "$1"; exit 1; }

PHP="$(command -v php || true)"
[ -z "$PHP" ] && [ -x /opt/homebrew/bin/php ] && PHP=/opt/homebrew/bin/php
[ -z "$PHP" ] && [ -x /usr/local/bin/php ] && PHP=/usr/local/bin/php
[ -n "$PHP" ] || stop "Cantoria is not fully installed on this Mac (php is missing)."
for f in phone.php phone_router.php karaoke_backend.php karaoke_standalone.json; do
  [ -f "$DEST/$f" ] || stop "Missing $f in $DEST. Press Update in Cantoria, then try again."
done

# The secure link, when Tailscale is here and signed in. It is what lets songs be saved on the phone.
TS="$(command -v tailscale || true)"
[ -z "$TS" ] && [ -x /Applications/Tailscale.app/Contents/MacOS/Tailscale ] && TS=/Applications/Tailscale.app/Contents/MacOS/Tailscale
[ -n "$TEST" ] && TS=""
NAME=""
if [ -n "$TS" ]; then
  NAME="$("$TS" status --json 2>/dev/null | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true); if (($j["BackendState"]??"")==="Running") echo rtrim($j["Self"]["DNSName"]??"", ".");')"
fi
# With the secure link the page answers this computer only; without it, the home Wi-Fi too.
BIND=127.0.0.1; [ -z "$NAME" ] && BIND=0.0.0.0

PLIST="$HOME/Library/LaunchAgents/$LABEL.plist"
mkdir -p "$HOME/Library/LaunchAgents" "$DEST/logs"
cat > "$PLIST" <<PL
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key><string>$LABEL</string>
  <key>ProgramArguments</key>
  <array>
    <string>/usr/bin/caffeinate</string><string>-s</string>
    <string>$PHP</string>
    <string>-S</string><string>$BIND:$PORT</string>
    <string>-t</string><string>$DEST</string>
    <string>$DEST/phone_router.php</string>
  </array>
  <key>EnvironmentVariables</key>
  <dict>
    <key>PATH</key><string>/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin</string>
    <key>PHP_CLI_SERVER_WORKERS</key><string>4</string>
  </dict>
  <key>WorkingDirectory</key><string>$DEST</string>
  <key>RunAtLoad</key><true/>
  <key>KeepAlive</key><true/>
  <key>StandardOutPath</key><string>$DEST/logs/phone.log</string>
  <key>StandardErrorPath</key><string>$DEST/logs/phone.log</string>
</dict>
</plist>
PL
launchctl bootout "gui/$(id -u)/$LABEL" 2>/dev/null
sleep 1
launchctl bootstrap "gui/$(id -u)" "$PLIST" 2>/dev/null || launchctl load "$PLIST" 2>/dev/null
sleep 2
CODE="$(curl -s -o /dev/null -m 10 -w '%{http_code}' "http://127.0.0.1:$PORT/phone.php")"
[ "$CODE" = "403" ] || stop "The phone page did not start (answer $CODE). Nothing else was changed."

# The key that only this computer's square carries (made by the page on that first visit).
KEY="$(cd "$DEST" && "$PHP" -r 'require "karaoke_backend.php"; echo trim((string)@file_get_contents(kar_data_dir()."/phone_key"));' 2>/dev/null)"
[ -n "$KEY" ] || stop "The phone key could not be read."

LINK=""
if [ -n "$NAME" ]; then
  HAS="$("$TS" serve status 2>/dev/null)"
  if printf '%s' "$HAS" | grep -q "127.0.0.1:$PORT"; then LINK="https://$NAME"; [ "$HTTPS" = 443 ] || LINK="$LINK:$HTTPS"
  elif [ "$HTTPS" = 443 ] && printf '%s' "$HAS" | grep -q "proxy "; then
    say "Tailscale on this Mac is already sharing something else, so it was left alone."
  else
    say "Turning on the secure link. If a web address appears below, open it, allow it, then run this again."
    "$TS" serve --bg --https="$HTTPS" "$PORT" & P=$!
    ( sleep 40; kill $P 2>/dev/null ) >/dev/null 2>&1 & W=$!
    wait $P && { LINK="https://$NAME"; [ "$HTTPS" = 443 ] || LINK="$LINK:$HTTPS"; }
    kill $W 2>/dev/null; wait $W 2>/dev/null
  fi
  [ -n "$LINK" ] || stop "The secure link is not on yet. Nothing is wrong with Cantoria; run this again after allowing it."
  NOTE="Keep Tailscale switched on in the iPhone too, signed in to the same account."
else
  LINK="http://$(scutil --get LocalHostName 2>/dev/null).local:$PORT"
  NOTE="Home Wi-Fi only. To save songs on the phone, install Tailscale on this Mac and the iPhone, sign in on both, and run this again."
fi

SQUARE="$HOME/.cantoria_phone_square.html"
( umask 077
  { echo '<!doctype html><meta charset="utf-8"><title>Cantoria on your iPhone</title><body style="font-family:-apple-system;text-align:center;background:#fff;color:#111">'
    echo '<h1>Point your iPhone camera at this square</h1><div id="q" style="display:inline-block;padding:24px"></div>'
    echo '<p>Then tap the yellow link. In Safari tap Share, then Add to Home Screen.</p>'
    echo "<p>$NOTE</p><script>"
    cat "$DEST/qrcode.min.js"
    echo "</script><script>new QRCode(document.getElementById('q'),{text:'$LINK/phone.php?k=$KEY',width:320,height:320});</script>"
  } > "$SQUARE" )
[ -z "$TEST" ] && open "$SQUARE"
say "Ready. The square is open in your browser. $NOTE"
