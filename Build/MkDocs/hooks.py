"""MkDocs hooks for the documentation site (see mkdocs.yml).

* Relative links from a page to files outside the documentation directory
  (README.md, UPGRADE.md, CONTRIBUTING.md, ...) or to directories without a
  page are rewritten to the file or directory on GitHub, branch main, so they
  keep working on the site as they do on GitHub.
* The 404 page sends old URLs of the API reference, which was published at
  the site root before, to the API reference under api/.
"""

import os
import posixpath
import re

BRANCH = "main"

# Inline Markdown links: [text](target) or [text](target "title")
LINK = re.compile(r"(\]\()([^)\s]+)((?:\s+\"[^\"]*\")?\))")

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


def _repository_root(config):
    return os.path.dirname(os.path.abspath(config["config_file_path"]))


def on_page_markdown(markdown, page, config, files, **kwargs):
    root = _repository_root(config)
    docs_dir = os.path.abspath(config["docs_dir"])
    page_dir = posixpath.dirname(page.file.src_uri)
    repository_url = config["repo_url"].rstrip("/")

    def rewrite(match):
        target = match.group(2)
        if re.match(r"^([a-z][a-z0-9+.-]*:|#|/)", target, re.IGNORECASE):
            return match.group(0)
        path, _, anchor = target.partition("#")
        resolved = posixpath.normpath(posixpath.join(page_dir, path))
        if files.get_file_from_path(resolved) is not None:
            return match.group(0)
        absolute = os.path.normpath(os.path.join(docs_dir, resolved))
        if not os.path.exists(absolute):
            # Left alone, MkDocs reports the broken link
            return match.group(0)
        relative = os.path.relpath(absolute, root).replace(os.sep, "/")
        kind = "tree" if os.path.isdir(absolute) else "blob"
        url = "%s/%s/%s/%s" % (repository_url, kind, BRANCH, relative)
        if anchor:
            url += "#" + anchor
        return match.group(1) + url + match.group(3)

    return LINK.sub(rewrite, markdown)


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
