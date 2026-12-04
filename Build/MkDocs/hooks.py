"""MkDocs hooks for the documentation site (see mkdocs.yml).

* Relative links from a page to files outside the documentation directory
  (e.g. ../UPGRADE.md) or to directories without a page are rewritten to the
  file or directory on GitHub, branch main, so they keep working on the site
  as they do on GitHub. Images outside the documentation directory are
  rewritten to their raw URL. A link to a directory with a README.md page
  goes to that page. Links in code are left alone.
* Such links must point to a file or directory tracked by git inside the
  repository; anchors of links to Markdown files are checked against their
  headings (GitHub-style). Otherwise a warning is logged, which fails the
  build in strict mode.
* The 404 page sends old URLs of the API reference, which was published at
  the site root before, to the API reference under api/.
"""

import logging
import os
import posixpath
import re
import subprocess

log = logging.getLogger("mkdocs.hooks")

BRANCH = "main"
RAW_URL = "https://raw.githubusercontent.com/CPS-IT/import-export-core/" + BRANCH

# Inline Markdown links and images: [text](target) or [text](target "title")
LINK = re.compile(r"(!?)(\[[^\]]*\]\()([^)\s]+)((?:\s+\"[^\"]*\")?\))")
FENCE = re.compile(r"^ {0,3}(`{3,}|~{3,})")
INLINE_CODE = re.compile(r"(`+).+?\1")
HEADING = re.compile(r"^ {0,3}#{1,6}\s+(.*?)\s*#*\s*$")
SCHEME = re.compile(r"^([a-z][a-z0-9+.-]*:|#|/)", re.IGNORECASE)

# Top-level directories of the phpDocumentor output
API_DIRECTORIES = ("classes", "namespaces", "packages", "files", "indices", "reports", "graphs")

REDIRECT = """<script>
(function () {
    var base = new URL(%s).pathname;
    var path = window.location.pathname;
    var match = path.indexOf(base) === 0 && path.slice(base.length).match(/^(%s)\\//);
    if (match) {
        window.location.replace(base + "api/" + path.slice(base.length) + window.location.hash);
    }
})();
</script>
"""

_tracked = None


def _repository_root(config):
    return os.path.dirname(os.path.abspath(config["config_file_path"]))


def _tracked_paths(root):
    """Files tracked by git and their directories, or None without git."""
    global _tracked
    if _tracked is None:
        try:
            output = subprocess.run(
                ["git", "ls-files", "-z"], cwd=root, capture_output=True, check=True
            ).stdout.decode("utf-8")
        except (OSError, subprocess.CalledProcessError):
            log.info("git is not available, checking links against the working tree")
            _tracked = (None, None)
            return _tracked
        files = set(filter(None, output.split("\0")))
        directories = set()
        for name in files:
            parent = posixpath.dirname(name)
            while parent and parent not in directories:
                directories.add(parent)
                parent = posixpath.dirname(parent)
        _tracked = (files, directories)
    return _tracked


def _kind(root, relative):
    """'blob' for a file, 'tree' for a directory, None if it is not tracked."""
    files, directories = _tracked_paths(root)
    if files is None:
        absolute = os.path.join(root, relative)
        if os.path.isfile(absolute):
            return "blob"
        return "tree" if os.path.isdir(absolute) else None
    if relative in files:
        return "blob"
    return "tree" if relative in directories else None


def _github_slugs(path):
    """Anchors GitHub creates for the headings of a Markdown file."""
    slugs = set()
    counts = {}
    fence = None
    with open(path, encoding="utf-8") as handle:
        for line in handle:
            opening = FENCE.match(line)
            if opening:
                if fence is None:
                    fence = opening.group(1)[0]
                elif opening.group(1)[0] == fence:
                    fence = None
                continue
            heading = fence is None and HEADING.match(line)
            if not heading:
                continue
            text = re.sub(r"\[([^\]]*)\]\([^)]*\)", r"\1", heading.group(1))
            text = re.sub(r"<[^>]+>", "", text).replace("`", "").replace("*", "")
            slug = re.sub(r"[^\w\- ]", "", text.strip().lower()).replace(" ", "-")
            number = counts.get(slug, 0)
            counts[slug] = number + 1
            slugs.add(slug if number == 0 else "%s-%d" % (slug, number))
    return slugs


def _rewrite_link(match, page, config, files):
    image, opening, target, closing = match.groups()
    if SCHEME.match(target):
        return match.group(0)
    root = _repository_root(config)
    docs_dir = os.path.abspath(config["docs_dir"])
    path, _, anchor = target.partition("#")
    resolved = posixpath.normpath(posixpath.join(posixpath.dirname(page.file.src_uri), path))
    if files.get_file_from_path(resolved) is not None:
        return match.group(0)
    if not image and files.get_file_from_path(posixpath.join(resolved, "README.md")) is not None:
        index = posixpath.join(path.rstrip("/") or ".", "README.md")
        return image + opening + index + ("#" + anchor if anchor else "") + closing
    relative = os.path.relpath(os.path.join(docs_dir, resolved), root).replace(os.sep, "/")
    if relative == ".." or relative.startswith("../"):
        log.warning("Doc file '%s' contains a link '%s' outside the repository.", page.file.src_uri, target)
        return match.group(0)
    kind = _kind(root, relative)
    if kind is None:
        # Left alone, MkDocs reports the broken link
        return match.group(0)
    if anchor and relative.endswith(".md") and anchor not in _github_slugs(os.path.join(root, relative)):
        log.warning(
            "Doc file '%s' contains a link '%s', but '%s' has no heading with the anchor '#%s'.",
            page.file.src_uri, target, relative, anchor,
        )
    if image:
        url = "%s/%s" % (RAW_URL, relative)
    else:
        url = "%s/%s/%s/%s" % (config["repo_url"].rstrip("/"), kind, BRANCH, relative)
    if anchor:
        url += "#" + anchor
    return image + opening + url + closing


def on_config(config, **kwargs):
    # Read the tracked files again on every build (mkdocs serve)
    global _tracked
    _tracked = None


def on_page_markdown(markdown, page, config, files, **kwargs):
    def rewrite_text(text):
        # Leave inline code alone
        parts = []
        position = 0
        for code in INLINE_CODE.finditer(text):
            parts.append(LINK.sub(lambda m: _rewrite_link(m, page, config, files), text[position:code.start()]))
            parts.append(code.group(0))
            position = code.end()
        parts.append(LINK.sub(lambda m: _rewrite_link(m, page, config, files), text[position:]))
        return "".join(parts)

    # Text outside fenced code blocks is rewritten in chunks, so that links
    # spanning lines are found
    output = []
    text = []
    fence = None
    for line in markdown.splitlines(keepends=True):
        opening = FENCE.match(line)
        if fence is None and not opening:
            text.append(line)
            continue
        if text:
            output.append(rewrite_text("".join(text)))
            text = []
        if opening:
            marker = opening.group(1)
            if fence is None:
                fence = marker
            elif marker[0] == fence[0] and len(marker) >= len(fence):
                fence = None
        output.append(line)
    output.append(rewrite_text("".join(text)))
    return "".join(output)


def on_post_build(config, **kwargs):
    not_found = os.path.join(config["site_dir"], "404.html")
    if not os.path.exists(not_found):
        return
    with open(not_found, encoding="utf-8") as handle:
        html = handle.read()
    script = REDIRECT % ('"%s"' % config["site_url"], "|".join(API_DIRECTORIES))
    html = html.replace("</body>", script + "</body>", 1)
    with open(not_found, "w", encoding="utf-8") as handle:
        handle.write(html)
