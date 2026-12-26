#!/usr/bin/env bash
set -euo pipefail

# WHOEVER CALLS THIS BOUNDS IT WITH `timeout`, and shows none of the text
# when it does not finish (issue #2075): the text is anybody's, and one rule
# once took minutes on a hundred bytes. Its expressions are read one way
# only since then, but a crafted text at GitHub's size limit can still cost
# the square of its length (thousands of tags whose only `>` is quoted).
#
# Removes what GitHub's rendered view hides but an agent reading the raw
# text sees (issue #1117, audit SEC-020): HTML comments and invisible
# Unicode. Reads the text on stdin, writes the cleaned text on stdout,
# and replaces every hidden run with one VISIBLE marker, so the removal
# itself can be seen by the maintainer reading the issue.
#
#   - every HTML comment `<!-- … -->`, multi-line, and an unclosed one up
#     to the end of the text, and its siblings GitHub renders as nothing:
#     declarations `<!X…>`, CDATA `<![CDATA[…]]>`, processing instructions
#     `<?…?>`. Inside a code block too: a fence does not make an agent
#     ignore what it reads, and the safer reading wins — a `<?php` snippet
#     in a report shows the marker, its original in the edit history;
#   - every Default_Ignorable_Code_Point: the property Unicode gives to
#     what renders as nothing — tag characters U+E0000–U+E0FFF that can
#     spell a whole ASCII instruction, zero-width characters, the soft
#     hyphen, invisible operators, the whole Bidi_Control set, variation
#     selectors that can encode bytes on the character before them, and
#     the rest. Two exceptions, both visible emoji: U+FE0E/U+FE0F (text or
#     emoji style), which go only in a run or next to another hidden
#     character, and U+200D between two pictographs (👩‍💻, 🏳️‍🌈), kept with
#     the emoji it joins;
#   - every Markdown link reference definition, `[label]: destination
#     "title"`, which GitHub renders as nothing at all — the classic
#     `[x]: # (an instruction)`. Matched as CommonMark defines it: label
#     and title may span lines (never a blank one), the destination is one
#     token, and a title, if any, is the last thing on its line — so
#     `[Vue warn]: Failed to mount component` is visible text and stays.
#     At any indentation, behind any block quote or list markers, and
#     inside code too, like an HTML comment: every exemption for where
#     Markdown "really" ends a quote, a list or a code block was a way
#     past this rule. The definition always goes, even one a link refers
#     to. What this costs is visible, never hidden: a link falls back to
#     plain text, and a code line shaped exactly like `[label]: token`
#     shows the marker, its original in the edit history;
#   - every footnote definition, `[^1]: text`, with the lines that continue
#     it: GitHub drops one nothing refers to, and deciding what "refers"
#     means (a reference in inline code renders nothing) is the same
#     approximation as above. A real footnote shows the marker instead;
#   - what Markdown and its HTML render as nothing, or only on an action
#     nobody takes (issue #1254): an entity spelling an invisible character
#     (the marker), a link whose text is empty and which carries a title
#     (the marker), the alternative text and title of every image (emptied,
#     the image still shows), the colour, phantom, CSS and tiny-size
#     commands of a formula (removed, their text shows), <sub>/<sup>/<small>
#     nested past one level (the outer level stays). A folded <details> is
#     kept folded behind a visible « ⚠️ [bloc replié : contenu non relu] »,
#     the warning an agent reads too; an `open` one hides nothing;
#   - and, since issue #1583, what GitHub never shows although no rule above
#     names it, because a list of hidden forms never converged: a link or an
#     anchor with no text, whatever it carries (the marker); every attribute
#     of a tag GitHub renders outside a short list of shown ones, or whose
#     value does not look like what it holds (the marker before the tag, the
#     rest kept); the MathJax macros that swallow their argument and the
#     negative spaces that push a text out of the formula (removed).
#
# `--bot` applies to a text a bot wrote. It keeps the repository's own
# markers — the exact forms its workflows write on issues, nothing looser:
# `<!-- external-source:<id> -->`, `<!-- external-source-fingerprint:<16
# hex>[:sans-analyse] -->`, `<!-- issue-fixed-comment: pull request #<n> -->`
# — and removes everything else like any text. A bot's issue can be edited
# by a person afterwards, and GitHub still names the bot as its author.
#
# Line endings are kept, each as it was: GitHub stores what its web editor
# sends with CRLF, a text can mix both, and the rules accept either rather
# than normalising — a text that only changed its line endings would be
# rewritten for nothing.
#
# `--title` applies to an issue title, which GitHub shows as plain text:
# nothing in it is Markdown, so the link-definition rule is not applied
# there — `[Bug]: le barème` is a title, not a hidden definition.
#
# Idempotent by construction: the marker contains none of the above, so a
# second pass changes nothing — which is what keeps the `edited` event the
# rewrite itself triggers from looping (.github/workflows/issue-sanitize.yml).
#
# One filter, used in every place that hands an issue to an agent: the
# sanitizing workflow and the triage job (scripts/sanitize-issue-thread.sh),
# and « fixe le backlog » reading a ticket (scripts/read-issue-thread.sh).
# Tested by scripts/strip-hidden-issue-content.test.sh.

MARKER='⚠️ [contenu caché retiré automatiquement]'
# Written before a folded <details> (issue #1254): its content is kept, but
# nobody saw it without unfolding the block.
FOLD='⚠️ [bloc replié : contenu non relu]'

mode="${1:-}"
TITLE=0
BOT=0
case "${mode}" in
    --title) TITLE=1 ;;
    --bot) BOT=1 ;;
    "") ;;
    *) echo "usage: $0 [--title|--bot]" >&2; exit 2 ;;
esac

# The ids of Core\ExternalSource\ExternalSources, the only ones an
# `<!-- external-source:<id> -->` marker may carry: a looser pattern would
# let a person editing a bot's issue keep any kebab-case sentence hidden.
# tests/Security/BacklogProjectScriptsTest.php fails when this list and the
# register differ, so a new source lands with its id here.
# BEGIN external-source ids
SOURCE_IDS='
    federal-fees
    federal-scout-path
    federal-data-protection
    federal-federation
    federal-insignia-placement
    federal-adult-quality-code
    federal-data-protection-file
    federal-desk
    osrm-demo-server-policy
    federal-home
    anthropic-console
    anthropic-api-keys
    anthropic-privacy
    anthropic-commercial-terms
    anthropic-privacy-short
    mistral-console
    mistral-api-keys
    mistral-privacy
    mistral-dpa
    mistral-terms-privacy
    scaleway-console
    scaleway-api-keys
    scaleway-buckets
    scaleway-applications
    scaleway-policies
    scaleway-privacy
    scaleway-contracts
    scaleway-model-catalogue
    hetzner-console
    cloudflare-dashboard
    cloudflare-privacy
    ovh-manager
    ovh-create-app
    google-cloud-console
    google-app-passwords
'
# END external-source ids
OWN_IDS="$(printf '%s' "${SOURCE_IDS}" | tr -s ' \n' '\n' | grep -v '^$' | paste -sd '|' -)"

# A warning of the regular expression engine is an error: past its repeat limit
# (65534 on some versions) it gives a rule up, warns and exits 0, and the text
# would leave with what that rule hides.
MARKER="${MARKER}" FOLD="${FOLD}" TITLE="${TITLE}" BOT="${BOT}" OWN_IDS="${OWN_IDS}" exec perl -Mwarnings=FATAL,regexp -CSDA -0777 -pe '
  # Every rule, again and again until the text stops changing: removing one
  # construct can join the halves of another around it — `<!\\phantom--`
  # becomes a comment once the formula rule has run, `&#x2\\phantom00B;` an
  # entity — after the rule that would have caught it. Each pass only ever
  # removes or marks, so the passes converge; the bound is a safeguard.
  for my $pass (1 .. 20) {
    my $was_pass = $_;
    my $m = $ENV{MARKER};
    utf8::decode($m) unless utf8::is_utf8($m);
    my $own = qr/<!-- (?:external-source:(?:$ENV{OWN_IDS})|external-source-fingerprint:[0-9a-f]{16}(?::sans-analyse)?|issue-fixed-comment: pull request #[0-9]+) -->/;
    # HTML comments, and the sibling constructs GitHub renders as nothing:
    # declarations, CDATA sections, processing instructions — closed, or
    # unclosed to the end of the text, as an HTML block runs.
    # An element whose contents the sanitizer of GitHub removes with it
    # (`<script>`, `<style>`, `<iframe>` and the like): text nobody sees,
    # closed by its own end tag or unclosed to the end of the text, as the
    # HTML parser reads it. The first unclosed one takes the rest, so a pile
    # of them costs one pass.
    my $removed = qr/<(?<rt>(?i:script|style|iframe|noscript|noembed|noframes))(?=[\s\/>]|\z)(?:[^>]*>.*?(?:<\/(?i:\k<rt>)[ \t\r\n]*>|\z)|[^>]*\z)/s;
    # A title is plain text, so `<script>` there is what it says, shown: the
    # elements the sanitizer removes only count in a body or a comment.
    my $html = $ENV{TITLE}
        ? qr/<!--.*?(?:-->|\z)|<!\[CDATA\[.*?(?:\]\]>|\z)|<![A-Za-z][^>]*(?:>|\z)|<\?.*?(?:\?>|\z)/s
        : qr/<!--.*?(?:-->|\z)|<!\[CDATA\[.*?(?:\]\]>|\z)|<![A-Za-z][^>]*(?:>|\z)|<\?.*?(?:\?>|\z)|$removed/s;
    # Only from a character one of them can start with: `<` alone, sixty
    # thousand times, was searched to the end of the text each time.
    s{(?=<[!?SsIiNn])($html)}{ my $c = $1; $ENV{BOT} && $c =~ m{\A$own\z} ? $c : $m }gse;
    # Invisible on their own. U+FE0E/U+FE0F choose text or emoji style, and
    # one alone after a character is ordinary (the ⚠️ of the marker ends in
    # one): only a run of them, or one touching another hidden character,
    # can carry anything, so only that goes.
    # Unicode marks every character meant to render as nothing
    # Default_Ignorable_Code_Point: the whole property, not a hand-picked
    # list that the next unlisted one walks past.
    my $hidden = qr/(?![\x{FE0E}\x{FE0F}])\p{Default_Ignorable_Code_Point}/;
    my $style  = qr/[\x{FE0E}\x{FE0F}]/;
    # U+200D joins emoji into one (a woman and a laptop, a flag and a
    # rainbow): a joiner between two pictographs is that emoji, visible,
    # and is kept whole. A joiner anywhere else is hidden like the rest.
    my $pict   = qr/\p{Extended_Pictographic}(?:$style|\p{Emoji_Modifier})?/;
    s/($pict(?:\x{200D}$pict)+)|(?:$hidden|$style)*$hidden(?:$hidden|$style)*|$style{2,}/defined $1 ? $1 : $m/ge;
    if (!$ENV{TITLE}) {
        # Issue #1254: what Markdown and its HTML render as nothing, or only
        # on an action nobody takes. None of it applies to a title, which
        # GitHub shows as plain text.
        #
        # An HTML entity spelling an invisible character renders exactly as
        # the character itself, which the rule above removes: `&#x200B;`,
        # `&#917577;`, `&zwj;`.
        my $named = qr/zwj|zwnj|shy|lrm|rlm|ZeroWidthSpace|NegativeVeryThinSpace|NegativeThinSpace|NegativeMediumSpace|NegativeThickSpace|NoBreak|InvisibleTimes|InvisibleComma|ApplyFunction|it|ic|af/;
        s{(?:&#(?:[xX][0-9A-Fa-f]{1,8}|[0-9]{1,8});|&(?:$named);)+}{
            my $run = $&;
            my $hides = 0;
            while ($run =~ /&#(?:[xX]([0-9A-Fa-f]+)|([0-9]+));|&($named);/g) {
                if (defined $3) { $hides = 1; next; }
                my $cp = defined $1 ? hex($1) : $2;
                $hides = 1 if $cp <= 0x10FFFF && chr($cp) =~ $hidden;
            }
            $hides ? $m : $run
        }ge;
        # A link whose text is empty shows nothing, and its title only on
        # hovering that nothing: `[](https://… "an instruction")`. The whole
        # link goes. A link with text keeps its title — it shows on hover
        # over words someone sees.
        my $ltitle = qr/"(?:[^"\\]|\\.)*"|\x27(?:[^\x27\\]|\\.)*\x27|\((?:[^()\\]|\\.)*\)/;
        # A destination as CommonMark reads it: in angle brackets, or a run
        # of non-space characters whose parentheses balance.
        # Each character is matched one way only (a run is possessive, a
        # parenthesis group is its own alternative), so an unbalanced
        # destination fails in linear time: the earlier form let a run be
        # matched by the character class or by the group, 2^n ways.
        # Parentheses nest 32 deep at most, the limit of the parser GitHub
        # uses: past it the text is no link and shows. Without a limit, each
        # `[](` of a pile read the whole pile again (issue #2075).
        my $nested = sub {
            my ($inside) = @_;
            my $group = qr/(?!)/;
            $group = qr/\((?>(?:$inside|$group)*)\)/ for 1 .. 32;
            return $group;
        };
        my $lgroup = $nested->(qr/[^\s()\\]++|\\./);
        my $ldest = qr/<[^<>\r\n]*>|(?>(?:[^\s()\\<]++|\\.|$lgroup)+)/;
        # What shows as nothing: spaces and line endings, every Unicode space
        # character written as itself (a no-break space, the typographic
        # spaces), and the entities that render as one (`&nbsp;`, `&#32;`).
        my $blank = qr/[ \t\r\n]|\p{Zs}|&(?:nbsp|ensp|emsp|emsp13|emsp14|numsp|puncsp|thinsp|ThinSpace|hairsp|VeryThinSpace|MediumSpace|ThickSpace|NonBreakingSpace);|&#(?:[xX]0*(?:20|[aA]0|200[0-9aA]|202[fF]|205[fF]|3000)|0*(?:32|160|819[2-9]|820[0-2]|8239|8287|12288));/;
        # `\!` is a MathJax negative thin space and the CommonMark escape of an
        # exclamation mark: either way it is replaced by the marker, never
        # silently dropped (`\![](…)` is not an image, and the removal
        # shows), and before the link rules so a second pass changes nothing.
        # An escaped backslash pair before it does not escape the exclamation mark.
        s{(?<!\\)((?:\\\\)*)(?:\\!)+}{$1$m}g;
        # CommonMark lets a line ending stand wherever a link allows a space,
        # before the closing parenthesis too.
        # The blanks before the destination are read one way only: given back
        # one by one, sixty thousand spaces cost the square of their number.
        s{(?<!!)\[(?:$blank)*\]\((?>(?:$blank)*)(?:(?:$ldest)[ \t\r\n]++|(?<=[ \t\r\n;]|\p{Zs}))(?:$ltitle)[ \t\r\n]*+\)}{$m}g;
        # Issue #1583: whatever it carries. Its destination shows nothing
        # either, and a destination can hold a whole sentence — in angle
        # brackets, in a code span, or just hyphenated — across lines (never
        # a blank one) and with nested parentheses, `a(b(c))`. Linear time
        # on an unbalanced one, like $ldest.
        my $nb = qr/(?!\r?\n[ \t]*\r?\n)/;
        my $anychar = qr/[^()\\\r\n]++|$nb[\r\n]|\\[^\r\n]?/;
        my $anygroup = $nested->($anychar);
        # The limit on parentheses is one of a bare destination: in angle
        # brackets, or in a title, they are characters like any other, at any
        # depth. So a destination is also read piece by piece, as a link.
        my $angled = qr/<(?:[^<>\\\r\n]++|\\[^\r\n])*+>/;
        my $gap    = qr/(?:[ \t]++|$nb[\r\n])/;
        my $pieces = qr/(?>(?:$nb(?:$blank))*)(?:$angled|$ldest)?+(?:$gap++(?:$ltitle))?+$gap*+/;
        my $anydest = qr/(?:(?>(?:$anychar|$anygroup)*)(?=\))|$pieces)/;
        s{(?<!!)\[(?:$blank)*\]\($anydest\)}{$m}g;
        # The attributes of a tag, read as the HTML tokenizer reads them:
        # a name runs to a space, `/`, `>` or `=` and needs no space before
        # it after a quoted value; a quoted value may hold a `>`; a quote
        # inside an unquoted value (`width=10\x27`) is just a character of it.
        # Atomic, so a tag that never closes cannot make the match backtrack.
        # Issue #2087: the blanks of HTML are these five, and no other. The
        # `\s` of Perl also takes the vertical tab and every Unicode space,
        # which a browser reads as ordinary characters of a name or a value: a
        # tag read with `\s` is not the tag the reader is shown.
        my $sp     = qr/[ \t\n\f\r]/;
        my $aname  = qr/[^ \t\n\f\r\/>][^ \t\n\f\r\/>=]*/;
        my $avalue = qr/"[^"]*"|\x27[^\x27]*\x27|[^ \t\n\f\r>]*/;
        my $attrs  = qr/(?>(?:[ \t\n\f\r\/]+|$aname(?:$sp*=$sp*(?:$avalue))?)*)/;
        # What may follow the name of a tag. Every rule that reads a tag and
        # then rewrites or drops it takes this one: with a wider class it would
        # turn text into a tag, `</video` and a non-breaking space into an end.
        my $named  = qr/(?=[ \t\n\f\r\/>])/;
        # The name of any tag, as HTML reads it: it runs to a blank, `/` or
        # `>`, whatever else it holds (`<a_b`, `<a.b`, `<source` and a
        # non-breaking space). An address between angle brackets is a link and
        # no tag. A `<` ends the run here, so that a pile of them is read once:
        # the tag it starts is then read on its own. Right after a backtick the
        # name stops at the next one: `<b` in inline code is no element with
        # the rest of the sentence for attributes.
        my $autolink = qr/[A-Za-z][A-Za-z0-9+.\-]{1,31}:[^ \t\r\n<>]*+>|[^ \t\r\n<>@:\/="\x27]++@[A-Za-z0-9.\-]++>/;
        my $anyname  = qr/(?!$autolink)(?:(?<=\x60<)[A-Za-z][^ \t\n\f\r\/><\x60]*+|(?<!\x60<)[A-Za-z][^ \t\n\f\r\/><]*+)/;
        # The name of a closing tag, read the same way after `</`.
        my $endname  = qr/(?:(?<=\x60<\/)[A-Za-z][^ \t\n\f\r\/><\x60]*+|(?<!\x60<\/)[A-Za-z][^ \t\n\f\r\/><]*+)/;
        # attributes_of <the text between the tag name and its `>`> →
        # a list of [name, value or undef], names as written.
        my $attributes_of = sub {
            my ($text) = @_;
            my @found;
            while ($text =~ /\G(?:[ \t\n\f\r\/]+|($aname)(?:$sp*=$sp*($avalue))?)/gc) {
                push @found, [$1, $2] if defined $1;
            }
            return @found;
        };
        # Rewrites `$_` as s/<open><attributes>>/…/g would, for what `$open`
        # matches up to the end of a tag name; `$each` takes the whole tag, the
        # text of its attributes and the captures of `$open`. By hand: a read
        # of attributes that reaches the end of the text is remembered step by
        # step, and the next one stops where it joins it. A pile of tags that
        # never close is then read once, not once per tag, which went past the
        # time limit of the filter (the reviewer of #2089).
        my $each_tag = sub {
            my ($open, $each) = @_;
            my ($out, $copied, %dead) = ("", 0);
            pos($_) = 0;
            while (/$open/gc) {
                # Not `$-[0]`, slow to count on a long decoded text.
                my ($from, @captures) = (pos($_), $1, $2);
                my $start = $from - length($&);
                my (@seen, $closed);
                while (1) {
                    if (/\G>/gc) { $closed = 1; last; }
                    my $at = pos($_);
                    last if $dead{$at} || !/\G(?:[ \t\n\f\r\/]++|$aname(?:$sp*+=$sp*+(?:$avalue))?+)/gc;
                    push @seen, $at;
                }
                if (!$closed) {
                    @dead{@seen} = (1) x @seen;
                    pos($_) = $start + 1;
                    next;
                }
                my $end = pos($_);
                $out .= substr($_, $copied, $start - $copied)
                    . $each->(substr($_, $start, $end - $start), substr($_, $from, $end - 1 - $from), @captures);
                $copied = $end;
                pos($_) = $end;
            }
            $_ = $out . substr($_, $copied) if $copied;
        };
        my $has = sub {
            my ($text, $wanted) = @_;
            return scalar grep { lc($_->[0]) eq $wanted } $attributes_of->($text);
        };
        # An image paints something only with an address: the first `src` is the
        # one HTML reads, and an empty one is none.
        my $img_shows = sub {
            my ($text) = @_;
            for my $attr ($attributes_of->($text)) {
                next unless lc($attr->[0]) eq "src";
                my $v = defined $attr->[1] ? $attr->[1] : "";
                $v =~ s/\A(["\x27])(.*)\1\z/$2/s;
                return $v =~ /\A\S+\z/ ? 1 : 0;
            }
            return 0;
        };
        # The tags GitHub renders, void ones included (`<br data-x>`).
        # Case-insensitive on its own: a flagless qr// resets the `i` of the
        # substitution around it, and GitHub renders `<SPAN>` like `<span>`.
        my $void  = qr/br|hr|wbr|img|input|source/i;
        my $known = qr/$void|a|abbr|b|bdo|blockquote|caption|cite|code|dd|del|details|dfn|div|dl|dt|em|figcaption|figure|h[1-6]|i|ins|kbd|li|mark|ol|p|picture|pre|q|rp|rt|ruby|s|samp|small|span|strike|strong|sub|summary|sup|table|tbody|td|tfoot|th|thead|time|tr|tt|ul|var|video/i;
        # Issue #1916: what a browser never shows of an element it renders. The
        # text between `<rp>` and `</rp>` (the parentheses a browser that
        # draws ruby annotations leaves out) and the fallback text of a
        # `<video>` or `<audio>` (shown only by a browser that cannot play
        # it) are hidden from the reader and read by an agent: they go
        # behind the marker. A `<source>` stays where it is; a `<track>`, which GitHub does not render,
        # is read by the rule for such tags, as anywhere else. A
        # marker already there is not content, so a second pass changes nothing.
        # Called twice. First before any rule that rewrites a tag, to cut off
        # what a tag nobody closes swallows (the reviewer of #2089): removing an
        # attribute with its open quote turned an end written inside it into a
        # real one. That call only ever removes the end of the text, so it adds
        # to what the second one removes, in its place among the rules.
        my $elements = sub {
            my ($tail_only) = @_;
            my $media = qr/<(?:source|track)$named$attrs>/i;
            my $hidden = sub {
                my ($open, $inner, $close) = @_;
                return $open . $inner . $close
                    if $open =~ /\A<rp/i && $inner =~ /\A\s*[()\[\]\x{FF08}\x{FF09}]\s*\z/;
                (my $text = $inner) =~ s/$media//g;
                $text =~ s/\Q$m\E//g;
                return $open . $inner . $close unless $text =~ /\S/;
                my $kept = join "", $inner =~ /($media)/g;
                return $open . $m . $kept . $close;
            };
            # Issue #2045 (the reviewer of #2070; chosen by the maintainer):
            # GitHub shows the contents of code as text, so a tag named in
            # code is no element, and the rules below, which since #2045
            # hide an unclosed element to the end of the text, would take a
            # report that quotes one with them. So code is set aside before
            # these three rules and put back after them, but only code that
            # is code however Markdown is read, since every place where this
            # script and GitHub disagree about code is a way past the rules:
            # an inline code span on a single line of at most 2000 characters
            # and with no dollar sign (GitHub reads math between dollars),
            # with no `|` in it (a table cell ends there), no `<` before it on
            # its line and no backslash before it, on a line of a paragraph
            # before any line that starts with a tag (an HTML block may begin
            # there); and a fence, only at the start of a line after a blank
            # line, to its closing fence, and only in a text with no list, no
            # quote, no $$ math block and no other line shaped like a fence (each may end or
            # start a code block where this reading would not). Nothing is set
            # aside when the text holds an element whose contents HTML reads
            # raw (pre, textarea, script...), a comment or a declaration, or
            # the characters used as the placeholder. Every line is read once.
            my @code;
            my $keep = sub { push @code, $_[0]; return "\x{E000}" . $#code . "\x{E001}" };
            my $tagged = qr/\A(?:[ \t]*(?:>|[*+-]|\d{1,9}[.)])(?=[ \t]|$))*[ \t]*</;
            my $fence_like = qr/\A {0,3}(?:`{3,}|~{3,})/;
            my $span_line = sub {
                my ($line) = @_;
                return $line if length($line) > 2000 || $line =~ /\$/;
                my $out = "";
                pos($line) = 0;
                while ($line =~ /\G((?:[^`\\]|\\.)*?)(`+)/gcs) {
                    my ($before, $run) = ($1, $2);
                    $out .= $before;
                    my $n = length $run;
                    my $rest = substr($line, pos($line));
                    if ($out !~ /</ && $rest =~ /\A([^`\r\n|]*(?:`+[^`\r\n|]+)*?)(?<!`)`{$n}(?!`)/) {
                        my $inner = $1;
                        $out .= $keep->($run . $inner . ("`" x $n));
                        pos($line) += length($inner) + $n;
                    } else {
                        $out .= $run;
                    }
                }
                return $out . substr($line, pos($line) // 0);
            };
            my $raw = qr/<(?:pre|textarea|script|style|xmp|plaintext|listing|noembed|noframes|iframe|noscript)/i;
            $raw = qr/$raw(?=[\s\/>])/;
            unless (/[\x{E000}\x{E001}]|$raw|<[!?]/) {
                my $fences = !/^[ \t]{0,3}(?:[*+-]|\d{1,9}[.)])(?:[ \t]|$)|^[ \t]{0,3}>|\$\$/m;
                my ($out, $after_blank, $fence, $block, $para, $stray) = ("", 1, undef, "", "", 0);
                my $flush = sub {
                    return if $para eq "";
                    my $open = 1;
                    for my $line (split /(?<=\n)/, $para) {
                        $open = 0 if $line =~ $tagged;
                        $out .= $open ? $span_line->($line) : $line;
                    }
                    $para = "";
                };
                for my $line (split /(?<=\n)/, $_) {
                    if (defined $fence) {
                        $block .= $line;
                        my ($fch, $flen) = (substr($fence, 0, 1), length $fence);
                        next unless $line =~ /\A {0,3}\Q$fch\E{$flen,}[ \t]*\r?\n?\z/;
                        (my $body = $block) =~ s/(\r?\n)\z//;
                        $out .= $keep->($body) . ($1 // "");
                        ($fence, $block, $after_blank) = (undef, "", 1);
                        next;
                    }
                    if ($line =~ $fence_like) {
                        if ($fences && $after_blank && $line =~ /\A {0,3}(`{3,}(?=[^`]*\z)|~{3,})/) {
                            $flush->();
                            ($fence, $block) = ($1, $line);
                            next;
                        }
                        $stray = 1;
                    }
                    if ($line =~ /\A[ \t]*\r?\n?\z/) {
                        $flush->();
                        $out .= $line;
                        $after_blank = 1;
                        next;
                    }
                    $para .= $line;
                    $after_blank = 0;
                }
                $flush->();
                $out .= $keep->($block) if defined $fence;
                # A line shaped like a fence that this reading did not open or
                # close means Markdown may see code where this does not, or the
                # reverse: then nothing is set aside.
                if ($stray) {
                    @code = ();
                } else {
                    $_ = $out;
                }
            }
            # The parentheses a ruby annotation is given by convention carry no
            # sentence: a lone bracket stays, anything longer goes. HTML lets
            # `</rp>` go when an `<rt>`, another `<rp>` or `</ruby>` follows: the
            # text then stops there, so the annotation after it is kept. A closing
            # tag may carry a trailing solidus (`</video/>`), which browsers accept.
            # The text is read tag by tag: a nested tag is taken whole, quoted
            # values included, so a `<rt ` inside a title is not a boundary.
            # Issue #2045: an element nobody closes stays open, as HTML reads
            # it, across blank lines and to the end of the text (an ancestor
            # closing it first is not looked for: the end is the safe reading).
            # So a `<rp>` or a `<video>` left open is hidden to there.
            # The attributes read exactly: after `=`, a quote opens a value that
            # only its twin closes. $attrs falls back to an unquoted value when
            # it never does, which is right to find an opening tag and wrong
            # here: that tag runs to the end of the text, an end written inside
            # it included (the reviewer of #2089).
            my $value = qr/"[^"]*"|\x27[^\x27]*\x27|(?!["\x27])[^ \t\n\f\r>]*+/;
            my $exact = qr/(?>(?:[ \t\n\f\r\/]+|[^ \t\n\f\r\/>][^ \t\n\f\r\/>=]*+(?:$sp*+=$sp*+(?:$value)|(?!$sp*+=)))*)/;
            my $stop = qr/<rt$named$exact>|<rp$named$exact>|<\/ruby[ \t\n\f\r\/]*>/i;
            # One step of the text of an element, read one way only (issue #2075):
            # a run without a `<`, a whole tag, or one character. Atomic, because
            # a tag that could also be read character by character gave 2^n
            # readings of n tags to a text with no end to find: a hundred bytes
            # held the filter for minutes.
            # The name runs to a blank, `/` or `>`, as HTML reads it: a tag
            # named with a letter outside that list (`<span_x`) was read one
            # character at a time, and an end quoted in it closed the element.
            # A `<` and a letter that make no whole tag are one that never ends:
            # the rest of the text is inside it.
            my $tag  = qr/<\/?[A-Za-z][^ \t\n\f\r\/>]*+$exact>/;
            my $step = qr/(?>[^<]++|$tag|<\/?[A-Za-z].*+|.)/s;
            # Two passes, so that an element closed further on is hidden to its
            # real end and no further: the closing tag or the stop first, then
            # the end of the text for what is still open.
            #
            # The closing tag has the name of the opening tag: another end tag is
            # ignored by the parser, and the text goes on to the real one. A
            # nested tag is read whole, so a quoted `</video>` is no boundary.
            #
            # A walk that found no end passed only by places no end can be
            # reached from: they are remembered, and a later walk that comes to
            # one stops there. So each place is read once, not once for every
            # element left open before it.
            # HTML closes an `<rp>` at `<rt>`, `<rp>` or `</ruby>` only when a
            # ruby is open and nothing opened inside the `<rp>` still is: outside
            # a ruby, or behind a `<b>`, what follows stays inside. Where each
            # `<rp>` stands in a ruby directly, read once, tag by tag: anything
            # but text and the tags of a ruby is taken to leave it, and so is a
            # line ending or a mark Markdown builds an element from. No attempt
            # is made to tell where its blocks end: a `>` alone ends a paragraph
            # in a quote, and the ruby with it (the reviewer of #2089).
            # The marker has brackets of its own: it is not one of them.
            my $mark = qr/[*_~\[\]\x60\$\\|]/;
            (my $marker = $m) =~ s/[^\x00-\x7F]/\x7F/g;
            utf8::downgrade($marker);
            my $in_ruby = sub {
                my ($flat) = @_;
                my (%at, $ruby);
                pos($flat) = 0;
                while (pos($flat) < length $flat) {
                    my $from = pos($flat);
                    if ($flat =~ /\G([^<]++)/gc) {
                        (my $run = $1) =~ s/\Q$marker\E//g;
                        $ruby = 0 if $ruby && ($run =~ /\n/ || $run =~ $mark);
                        next;
                    }
                    if ($flat =~ /\G<ruby$named$exact>/gci) { $ruby = 1; next; }
                    if ($flat =~ /\G<rp$named$exact>/gci) { $at{$from} = 1 if $ruby; next; }
                    next if $flat =~ /\G<(?:\/rp|\/?rt|\/?rb|\/?rtc|br|wbr)$named$exact>/gci;
                    $ruby = 0;
                    # A tag nobody closes holds the rest: no ruby after it.
                    last unless $flat =~ /\G(?:$tag|<(?![A-Za-z\/]))/gc || $flat =~ /\G<(?=\/[^A-Za-z])/gc;
                }
                return \%at;
            };
            my $hide = sub {
                my ($opening, $end_of, $unsure_of, $to_text_end) = @_;
                my (@lengths, %no_end);
                my $copied = 0;
                # Read on a copy of the same length in ASCII: Perl counts the
                # characters of any other text from its start at every place,
                # the square again. Nothing outside ASCII means anything to
                # these expressions, a Unicode space included (issue #2087).
                my $flat = $_;
                $flat =~ s/[^\x00-\x7F]/\x7F/g;
                utf8::downgrade($flat);
                # Past the last `>` no tag can be whole: not looked for there.
                my $last = rindex($flat, ">");
                my $ruby_at;
                while ($flat =~ /$opening/g) {
                    my ($name, $start, $after) = (lc $1, $-[0], $+[0]);
                    # Whether the walk may still take an omitted `</rp>`.
                    my $omits = $name eq "rp" && ($ruby_at //= $in_ruby->($flat))->{$start} ? 1 : 0;
                    my $end = $end_of->{$name};
                    my $unsure = $unsure_of->{$name};
                    my ($at, $next, @walked) = ($after);
                    while (!$no_end{$name}{"$at:$omits"}) {
                        pos($flat) = $at;
                        if ($flat =~ /\G$end/gc) { $next = $+[0]; last; }
                        pos($flat) = $at;
                        if ($omits && $flat =~ /\G(?=$stop)/gc) { $next = $at; last; }
                        pos($flat) = $at;
                        if ($flat =~ /\G$unsure/gc) { ($at, $next) = (length $flat) x 2; last; }
                        pos($flat) = $at;
                        if ($flat =~ /\G<(?:video|audio|rp)$named/gci) { ($at, $next) = (length $flat) x 2; last; }
                        pos($flat) = $at;
                        push @walked, "$at:$omits";
                        if ($at > $last ? $flat =~ /\G(?>[^<]++|<)/gc : $flat =~ /\G$step/gc) {
                            my $to = $+[0];
                            # A tag other than a line or word break opens
                            # something, or may.
                            pos($flat) = $at;
                            $omits = 0 if $omits && $flat =~ /\G<(?!(?:br|wbr)$named)[\/A-Za-z]/i;
                            # A mark of Markdown may open an element around
                            # what follows (`**a<rt>b**`), or make code of it.
                            if ($omits && substr($flat, $at, 1) ne "<") {
                                (my $run = substr($flat, $at, $to - $at)) =~ s/\Q$marker\E//g;
                                $omits = 0 if $run =~ $mark;
                            }
                            $at = $to;
                            next;
                        }
                        # The end of the text.
                        $next = $at if $to_text_end;
                        last;
                    }
                    if (defined $next) {
                        # Before the element, its opening tag, its text, its end.
                        push @lengths, $start - $copied, $after - $start, $at - $after, $next - $at;
                        $copied = $next;
                    } else {
                        @{$no_end{$name}}{@walked} = (1) x @walked;
                    }
                    pos($flat) = defined $next ? $next : $after;
                }
                return unless @lengths;
                # Cut in one go, for the same reason.
                my @parts = unpack join("", map { "a$_" } @lengths, "*"), $_;
                my $out = "";
                while (@parts > 1) {
                    my ($before, @element) = splice @parts, 0, 4;
                    $out .= $before . $hidden->(@element);
                }
                $_ = $out . $parts[0];
            };
            my %ends = (
                rp    => qr/<\/rp[ \t\n\f\r\/]*>/i,
                video => qr/<\/video[ \t\n\f\r\/]*>/i,
                audio => qr/<\/audio[ \t\n\f\r\/]*>/i,
            );
            # An end carrying anything else (`</video y>`, or a blank and then a
            # non-breaking space) closes the element in an HTML block and is
            # text in a paragraph. Whichever way it is read, the other one can
            # show what the filter keeps: nothing after it is trusted (the
            # reviewer of #2089).
            my %unsure = (
                rp    => qr/<\/(?:rp|ruby)[ \t\n\f\r\/](?![ \t\n\f\r\/]*>)/i,
                video => qr/<\/video[ \t\n\f\r\/](?![ \t\n\f\r\/]*>)/i,
                audio => qr/<\/audio[ \t\n\f\r\/](?![ \t\n\f\r\/]*>)/i,
            );
            # A tag read up to a quoted value that is never closed.
            my $open_quote = qr/<\/?[A-Za-z][^ \t\n\f\r\/>]*+$exact[^ \t\n\f\r\/>][^ \t\n\f\r\/>=]*+$sp*+=$sp*+["\x27]/;
            # What the first call cuts, to the end of the text: from a tag
            # nobody closes, which holds the rest, or from a tag that carries
            # the opening of a hidden element inside it (a quoted value), read
            # as an opening by the walk, which would then cut through the quote.
            # Only where one of these elements is named, before it or after; a
            # quoted value nobody closes is cut in any tag, since in an HTML
            # block the browser shows nothing after it.
            my $cut = sub {
                my $flat = $_;
                $flat =~ s/[^\x00-\x7F]/\x7F/g;
                utf8::downgrade($flat);
                my $last = rindex($flat, ">");
                my $opening = qr/<(?:video|audio|rp)$named/i;
                my ($at, $seen) = (0, 0);
                my $from;
                while ($at < length $flat) {
                    pos($flat) = $at;
                    if ($flat =~ /\G[^<]++/gc) { $at = pos($flat); next; }
                    if ($at < $last && $flat =~ /\G$tag/gc) {
                        my $read = substr($flat, $at, pos($flat) - $at);
                        if (substr($read, 1) =~ $opening) { $from = $at; last; }
                        $seen ||= $read =~ /\A$opening/;
                        $at = pos($flat);
                        next;
                    }
                    pos($flat) = $at;
                    if ($flat =~ /\G<\/?[A-Za-z]/gc) {
                        pos($flat) = $at;
                        $from = $at if $seen || substr($flat, $at) =~ $opening || $flat =~ /\G$open_quote/gc;
                        last;
                    }
                    $at++;
                }
                $_ = substr($_, 0, $from) . $m if defined $from;
            };
            for my $names ($tail_only ? () : (qr/rp/i, qr/video|audio/i)) {
                for my $to_text_end (0, 1) {
                    $hide->(qr/<($names)$named$attrs>/, \%ends, \%unsure, $to_text_end);
                }
            }
            $cut->() if $tail_only;
            # The code set aside above goes back; what an open element hid
            # went with it, behind the marker.
            s{\x{E000}(\d+)\x{E001}}{$code[$1]}g;
        };
        $elements->(1);
        # The alternative text of an image and title show only when it fails to
        # load, or on hover: a transparent pixel can carry a whole
        # instruction there. Both are emptied, for every image — the image
        # itself still shows, and its original stays in the edit history.
        # Its description may nest brackets, as CommonMark allows.
        my $desc = qr/(?<desc>\[(?:[^\[\]\\]|\\.|(?&desc))*\])/;
        s{!$desc\([ \t\r\n]*($ldest)(?:[ \t\r\n]+(?:$ltitle))?[ \t\r\n]*\)}{![]($2)}g;
        s{(<img\b)($attrs)>}{
            my ($tag, $text, $all) = ($1, $2, $&);
            my @found = $attributes_of->($text);
            # A repeated name: only the first one is read by HTML, the rest is
            # free text nobody sees.
            # Its removal is announced by the marker; the emptied alt and title
            # stay silent, as above.
            my (%seen, $repeated);
            my @kept = grep {
                my $name = lc $_->[0];
                $name ne "alt" && $name ne "title" && (!$seen{$name}++ || !($repeated = 1))
            } @found;
            @kept == @found
                ? $all
                : ($repeated ? $m : "") . join(" ", $tag, map { defined $_->[1] ? "$_->[0]=$_->[1]" : $_->[0] } @kept) . ">"
        }gie;
        # An element with nothing to show — blanks, or elements that hold only
        # such, `<span><span></span></span>`, up to 1024 tokens deep (an
        # `<img>` or text shows, so stops the search) — shows nothing: an anchor then
        # goes whatever it carries, a `name`, an `href`, a `data-*`; any other
        # element goes when it carries a title, shown only on hovering its
        # text. Read as a loop over a bounded number of tokens, never a
        # recursive pattern: an unclosed pile of tags then costs time in
        # proportion to its size, not to its square.
        {
            my ($out, $copied, $at) = ("", 0, 0);
            # A budget for the whole text, so a pile of candidates that never
            # close costs a bounded time; a candidate the budget cannot read to
            # its end is treated as empty (its title goes), never trusted.
            my $budget = 100000;
            pos($_) = 0;
            while (/<($known)$named($attrs)>/gi) {
                my ($tag, $text, $start, $after) = ($1, $2, $-[0], $+[0]);
                next if $tag =~ /\A(?:br|hr|wbr|img|input|source)\z/i;
                # A video paints something only with a source or a poster: one
                # with neither is an empty box, whose title nobody can hover.
                next if lc($tag) eq "video" && ($has->($text, "src") || $has->($text, "poster"));
                next unless lc($tag) eq "a" || $has->($text, "title");
                my ($q, $end, @stack) = ($after);
                # Unread unless the walk ends on something it can judge: out of
                # steps or out of budget, the title is never trusted.
                my $unread = 1;
                for my $step (1 .. 1024) {
                    if ($budget-- <= 0) { last; }
                    pos($_) = $q;
                    if (/\G(?:$blank)+/gc) { $q = pos($_); next; }
                    # The marker an earlier pass left where it removed hidden
                    # content: nothing the reader sees, so not a reason to
                    # trust the title (`<span title="x"><!-- c --></span>`).
                    if (/\G\Q$m\E/gc) { $q = pos($_); next; }
                    # A comment the bot keeps (its own markers) shows nothing too.
                    if (/\G$own/gc) { $q = pos($_); next; }
                    # A line break, a word break or a <source> shows nothing.
                    if (/\G<(?:br|wbr|source)$named$attrs>/gci) { $q = pos($_); next; }
                    # An image with no address shows nothing; one with an address
                    # shows, and falls through to the end of the walk.
                    if (/\G<img$named($attrs)>/gci) {
                        my $image_attrs = $1;
                        if (!$img_shows->($image_attrs)) { $q = pos($_); next; }
                        pos($_) = $q;
                    }
                    # A video that has a source or a poster shows: not empty.
                    my $video_shows = /\G<video$named($attrs)>/i && ($has->($1, "src") || $has->($1, "poster"));
                    if (!$video_shows && /\G<(?!(?:br|hr|wbr|img|input|source)[ \t\n\f\r\/>])($known)$named$attrs>/gci) {
                        push @stack, lc $1;
                        $q = pos($_);
                        next;
                    }
                    if (/\G<\/($known)$sp*>/gci) {
                        my $name = lc $1;
                        # The innermost open element of that name, and what it
                        # held, closes (a tag left open inside is closed with it,
                        # as HTML does); the candidate itself ends the walk; a
                        # closing tag that matches nothing shows nothing.
                        my $open;
                        for my $i (reverse 0 .. $#stack) {
                            if ($stack[$i] eq $name) { $open = $i; last; }
                        }
                        if (defined $open) { splice @stack, $open; $q = pos($_); next; }
                        if ($name eq lc $tag) { $end = pos($_); last; }
                        $q = pos($_);
                        next;
                    }
                    # A tag the sanitizer of GitHub removes (an unlisted name,
                    # `<sometag>`) shows nothing either, closing ones too; an
                    # image, a rule and a checkbox show, but their closing tags
                    # (`</img>`, which HTML drops) show nothing. Letters, digits
                    # `<https://…>` is an autolink, text.
                    if (/\G<(?:\/|(?!(?:hr|img|input|video)[ \t\n\f\r\/>]))$anyname$named$attrs>/gci) { $q = pos($_); next; }
                    # The text ends inside the element: nothing shown so far, and
                    # HTML closes it there. Never trusted.
                    last if $q >= length($_);
                    # Something that shows (text, an image, a rule): not empty.
                    $unread = 0;
                    last;
                }
                if (defined $end) {
                    $out .= substr($_, $copied, $start - $copied) . $m;
                    $copied = $end;
                    pos($_) = $end;
                } elsif ($unread) {
                    # Out of budget: only this opening tag goes, so a title it
                    # carries is never read as visible.
                    $out .= substr($_, $copied, $start - $copied) . $m;
                    $copied = $after;
                    pos($_) = $after;
                } else {
                    pos($_) = $after;
                }
            }
            $_ = $out . substr($_, $copied) if $copied;
        }
        # Issue #1583: a link whose text is only blanks, line breaks or tags
        # holding nothing — `[<wbr>](…)`, `[<span></span>](…)` — shows no text
        # either, whatever its destination. Every alternative starts with its
        # own character, so the run is read one way only.
        my $nothing = qr/(?>(?:$blank|\Q$m\E|$own|<(?:br|wbr|source)$named$attrs>|<(?:\/|(?!(?i:hr|input)[ \t\n\f\r\/>]))$anyname$named$attrs>)*)/;
        # A video with a source or a poster, or an image with an address, in the
        # text shows: the link is kept.
        s{(?<!!)\[($nothing)\]\($anydest\)}{
            my ($all, $text, $keep) = ($&, $1, 0);
            while ($text =~ /<video$named($attrs)>/gi) {
                my $text_attrs = $1;
                $keep = 1 if $has->($text_attrs, "src") || $has->($text_attrs, "poster");
            }
            while ($text =~ /<img$named($attrs)>/gi) {
                my $image_attrs = $1;
                $keep = 1 if $img_shows->($image_attrs);
            }
            $keep ? $all : $m
        }ge;
        # Issue #1583: any attribute GitHub removes or never shows carries free
        # text nobody sees — `data-*`, `align="…"`, `name`, `id`, `class`,
        # `headers`, `srcset`. A list of the hidden forms never converged
        # (every audit found a new one), so this is the other way round: of
        # the tags GitHub renders, only a short list of attributes survives,
        # and each value must look like what the attribute holds. The rest
        # is replaced by the marker, written before the tag, which keeps
        # what it could show. In code too, like every rule here.
        my $unquoted = sub {
            my ($v) = @_;
            return "" unless defined $v;
            $v =~ s/\A(["\x27])(.*)\1\z/$2/s;
            return $v;
        };
        my $attribute_ok = sub {
            my ($tag, $name, $value) = @_;
            ($name, $tag) = (lc $name, lc $tag);
            my $v = $unquoted->($value);
            # An attribute counts only on the tags that use it: `href` on a
            # `<span>` is shown nowhere, and can hold anything.
            # Shown on hovering something visible: a line break, a word break, a
            # rule or a <source> has nothing to hover.
            return 1 if $name eq "title" && $tag !~ /\A(?:br|wbr|hr|source)\z/;
            return 1 if $name eq "href" && $tag eq "a" && $v =~ /\A\S+\z/;
            return 1 if $name eq "src" && $tag eq "img" && $v =~ /\A\S+\z/;
            # `open` is a boolean attribute: its presence opens the block, whatever
            # its value (`open="true"`). Only a value that reads as a flag is
            # kept; a sentence there is free text nobody sees.
            return 1 if $name eq "open" && $tag eq "details" && $v =~ /\A(?:open|true|false|yes|no|on|off|[01])?\z/i;
            # A size of zero shows nothing (`<img width="0">`, a 0x0 image under a
            # title), so it is no size worth keeping: the attribute goes.
            return 1 if $name =~ /\A(?:width|height)\z/ && $tag =~ /\A(?:img|video|table|td|th)\z/ && $v =~ /\A[0-9]{1,5}(?:%|px)?\z/ && $v !~ /\A0+(?:%|px)?\z/;
            return 1 if $name =~ /\A(?:colspan|rowspan)\z/ && $tag =~ /\A(?:td|th)\z/ && $v =~ /\A[0-9]{1,4}\z/;
            return 1 if $name eq "start" && $tag eq "ol" && $v =~ /\A-?[0-9]{1,9}\z/;
            return 1 if $name eq "align" && $tag =~ /\A(?:p|div|h[1-6]|img|caption|table|tbody|thead|tfoot|tr|td|th)\z/
                && $v =~ /\A(?:left|right|center|justify|top|middle|bottom)\z/i;
            return 1 if $name eq "valign" && $tag =~ /\A(?:tbody|thead|tfoot|tr|td|th)\z/
                && $v =~ /\A(?:top|middle|bottom|baseline)\z/i;
            # The checkbox of a task list and a video: an address without a
            # space, a few boolean flags, a type that is `checkbox`.
            return 1 if $name eq "src" && $tag eq "video" && $v =~ /\A\S+\z/;
            return 1 if $name eq "poster" && $tag eq "video" && $v =~ /\A\S+\z/;
            return 1 if $name eq "type" && $tag eq "input" && $v =~ /\Acheckbox\z/i;
            return 1 if $name =~ /\A(?:checked|disabled)\z/ && $tag eq "input" && $v =~ /\A(?:checked|disabled|true|false|yes|no|on|off|[01])?\z/i;
            return 1 if $name =~ /\A(?:controls|loop|muted|playsinline)\z/ && $tag eq "video" && $v =~ /\A(?:controls|loop|muted|playsinline|true|false|yes|no|on|off|[01])?\z/i;
            if ($tag eq "source") {
                return 1 if $name eq "srcset" && $v =~ /\A\S+(?:[ ]+[0-9.]+[wx])?\z/;
                return 1 if $name eq "media" && $v =~ /\A\([a-z-]+:[ ]*[a-z0-9-]+\)\z/i;
                return 1 if $name eq "type" && $v =~ /\A[a-z]+\/[a-z0-9.+-]+\z/i;
            }
            return 0;
        };
        # A tag of another name, and a closing tag, are matched too and left as
        # they are, for the rule that removes all their attributes further down:
        # read whole, so that nothing written in one of their quoted values is
        # rewritten, which could take the closing quote with it.
        $each_tag->(qr/<(?:($known)$named|(?:$anyname|\/$endname)$named)/i, sub {
            my ($all, $text, $tag) = @_;
            my @found = defined $tag ? $attributes_of->($text) : ();
            # Only the first of a repeated name is read by HTML: the others are
            # free text nobody sees (`<span title="a" title="b">`).
            my %seen;
            my @kept = grep { !$seen{lc $_->[0]}++ && $attribute_ok->($tag, $_->[0], $_->[1]) } @found;
            @kept == @found
                ? $all
                : $m . join(" ", "<$tag", map { defined $_->[1] ? "$_->[0]=$_->[1]" : $_->[0] } @kept) . ">";
        });
        # Mathematics GitHub renders with MathJax: a colour (white on the
        # light theme, the background on the dark one), a phantom, a CSS
        # style or class, a tiny size can each hide text in plain sight.
        # The command goes and its text shows, in the colour of the formula
        # and size. Everywhere, not only between `$`: a formula has four
        # delimiters, and every exemption was a way past the rule.
        # Until nothing changes: removing one command can join the halves of
        # another around it (`\co\style{x}lor{white}`).
        my $arg = qr/\{(?:[^{}]|\{[^{}]*\})*\}/;
        my $was;
        do {
            $was = $_;
            s{\\fcolorbox\s*(?:\[[^\]]*\])?\s*$arg\s*$arg}{}g;
            s{\\(?:color|textcolor|colorbox|mathcolor|pagecolor)\s*(?:\[[^\]]*\])?\s*$arg}{}g;
            s{\\(?:class|cssId|style|htmlStyle|htmlClass|htmlId|htmlData)\s*$arg}{}g;
            s{\\(?:[hv]?phantom|tiny|Tiny|scriptsize|scriptscriptstyle)(?![A-Za-z])}{}g;
            # Issue #1583: a macro swallows its argument (`\def\x#1{}\x{…}`),
            # a negative space pushes the text out of the formula.
            # Behind the marker, not silently: without its keyword what is left
            # does not parse, so the argument stays unread and the removal must show.
            s{\\(?:[gex]?def|let|futurelet|newcommand|renewcommand|providecommand|DeclareMathOperator|newenvironment|renewenvironment)\*?(?![A-Za-z])}{$m}g;
            s{\\(?:(?:hspace\*?|kern|mkern|hskip|mskip|mspace)\s*\{\s*-[^{}]*\}|(?:kern|mkern|hskip|mskip)\s*-\s*[0-9.,]+(?:\s*(?:true\s*)?(?:em|ex|pt|mu|cm|mm|in|pc|bp|dd|cc|sp)(?![A-Za-z]))?|(?:negthinspace|negmedspace|negthickspace)(?![A-Za-z]))}{}g;
        } while ($_ ne $was);
        $elements->(0);
        # Text nested in <sub>, <sup> or <small> shrinks at every level until
        # nobody can read it: only the outermost level is kept.
        # Tracked as HTML parses them: a stack of the open names, a close
        # matching one of them closing it and those above it, and a close
        # matching none ignored — and removed, so a stray `</sup>` cannot
        # reset the count while the browser keeps the levels open.
        my @open;
        s{<(/?)(sub|sup|small)(?![^ \t\n\f\r\/>])[^>]*>}{
            my ($close, $name, $all) = ($1, lc $2, $&);
            if (!$close) {
                push @open, $name;
                @open == 1 ? $all : "";
            } else {
                my ($at) = grep { $open[$_] eq $name } reverse 0 .. $#open;
                if (!defined $at) {
                    "";
                } else {
                    splice @open, $at;
                    @open ? "" : $all;
                }
            }
        }gie;
        # A folded <details> shows only its summary until someone opens it:
        # an agent reads what is inside as if it had been seen. It stays
        # folded — a log belongs there — behind a visible warning, which the
        # agent reads too. `<details open>` hides nothing and is left alone.
        my $fold = $ENV{FOLD};
        utf8::decode($fold) unless utf8::is_utf8($fold);
        s{<details\b($attrs)>}{
            my ($all, $text, $at) = ($&, $1, $-[0]);
            # What comes just before, not the whole text: read again for each
            # block, it made a pile of them cost the square of its size. As far
            # back as the indentation goes, then the length of a warning: one
            # cut in half was not seen, and written again on every pass. The
            # character put in front of a cut stands for the text cut off.
            my $back = 256;
            $back *= 2 while $back < $at && substr($_, $at - $back, $back) =~ /\A[ \t\r\n>]*\z/;
            $back += length($fold) + 2;
            my $before = $at > $back ? "x" . substr($_, $at - $back, $back) : substr($_, 0, $at);
            # An attribute named open, never the word inside a value.
            my $seen = $has->($text, "open")
                || $before =~ /\Q$fold\E[ \t]*(?:\r?\n(?:[ \t]|>)*)?\z/;
            my ($cont) = $before =~ /(?:\A|\n)((?:[ \t]|>)*)\z/;
            my $eol = $before =~ /\r\n(?:[ \t]|>)*\z/ ? "\r\n" : "\n";
            $seen ? $all : defined $cont ? "$fold$eol$cont$all" : "$fold $all"
        }gie;
        # A newline, but never a blank line, may sit inside a label or title.
        my $nl    = qr/\r?\n(?![ \t]*\r?\n)/;
        # Any indentation and any block quote or list markers, nested or
        # lazy: approximating where CommonMark ends a container is exactly
        # how a hidden definition slipped past each earlier version.
        my $cont  = qr/(?:[ \t]|>|[-*+](?=[ \t])|\d{1,9}[.)](?=[ \t]))*/;
        my $label = qr/\[(?!\^)(?:[^\[\]\\\r\n]|\\.|$nl)+\]/;
        my $dest  = qr/<(?:[^<>\\\r\n]|\\.)*>|[^\s<]\S*/;
        my $title = qr/"(?:[^"\\\r\n]|\\.|$nl)*"|\x27(?:[^\x27\\\r\n]|\\.|$nl)*\x27|\((?:[^()\\\r\n]|\\.|$nl)*\)/;
        # A line ends in LF or CRLF, and keeps whichever it had.
        # A footnote definition, `[^x]: text`: GitHub drops one nothing
        # refers to, and a reference only counts where Markdown renders it,
        # so it always goes — its first line, the lines that run on from it
        # (lazy continuation), and indented paragraphs after a blank line.
        my $line  = qr/[^\r\n]*/;
        my $more  = qr/(?:\r?\n(?![ \t]*\r?$)$line)*/m;
        s/^($cont)\[\^[^\]\r\n]+\]:$line$more(?:(?:\r?\n[ \t]*)*\r?\n(?:[ ]{4}|\t)$line$more)*/$1$m/gm;
        s/^($cont)$label:[ \t]*(?:\r?\n)?[ \t]*(?:$dest)(?:(?:[ \t]+|[ \t]*\r?\n[ \t]*)(?:$title))?[ \t]*(?=\r?$)/$1$m/gm;
        # Last, so a link reference definition with an address in angle
        # brackets (`[x]: <a b c>`) is read as one first. A tag GitHub does
        # not render is removed by its sanitizer, whatever it
        # carries: its attributes show nowhere, so none survives, whatever its
        # name; `<https://…>` and `<me@example.org>` are autolinks. A closing
        # tag shows nothing either and HTML discards whatever it carries
        # (`</div title="x">`). One pass for both: read apart, a tag written in
        # a quoted value of a closing tag was rewritten first, and its closing
        # quote went with it (the reviewer of #2089).
        $each_tag->(qr/<(?:(?!(?:$known)$named)($anyname)$named|(\/$endname)$named)/i, sub {
            my ($all, $text, $name, $closing) = @_;
            my $tag = defined $name ? $name : $closing;
            return $attributes_of->($text) ? $m . "<$tag>" : $all;
        });
    }
    # The marker ends in `]`: right before a `(` it would be the text of a
    # link whose destination is what was visible (`\!(…)`). A space keeps
    # them apart; the destination then shows as the text it is.
    s{(\Q$m\E)(?=\()}{$1 }g;
    last if $_ eq $was_pass;
  }
'
