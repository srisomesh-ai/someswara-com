# YouTube agent skills (vendored)

The `yt-*` folders are copied from https://github.com/Jakeschincariol/youtube-agent-skill
(commit a2feb21, MIT licence, see `YT-SKILLS-LICENSE`). Temporary home: these will move to a
separate repository later.

Commands: /yt-script, /yt-package, /yt-edit, /yt-comment, /yt-plan, /yt-viral, /yt-retention,
/yt-shorts, /yt-seo, /yt-chapters, /yt-audit. No API key or paid service needed; helper scripts
use plain Python 3.

Voice profile: the skills read `~/.claude/youtube/voice.md`. Fill in
`.claude/youtube/voice.template.md` and copy it there (or ask Claude to write it from three videos).

Golden Gates draft: `.claude/youtube/voice.md`. Copy it with
`mkdir -p ~/.claude/youtube && cp .claude/youtube/voice.md ~/.claude/youtube/voice.md`.
