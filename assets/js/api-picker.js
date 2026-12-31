/**
 * API search box: type to search ApiClay, or paste a cURL command.
 *
 * Load on ApiClay: a search needs 3 characters, runs at most once every 2 seconds, and is
 * remembered until the page closes. A pasted cURL command or link is read here, with no call.
 */
(function (root) {
  "use strict";

  var __ = root.wp.i18n.__;
  var sprintf = root.wp.i18n.sprintf;

  var MIN_CHARS = 3;
  var SEARCH_EVERY_MS = 2000;
  var TYPING_PAUSE_MS = 500;

  // Splits a cURL command the way a shell does: quotes, backslashes and line ends.
  function splitCommand(text) {
    var words = [];
    var word = "";
    var open = false;
    var quote = "";
    for (var i = 0; i < text.length; i++) {
      var ch = text[i];
      if (quote === "'") {
        if (ch === "'") quote = "";
        else word += ch;
      } else if (ch === "\\" && (text[i + 1] === "\n" || text[i + 1] === "\r")) {
        i += text[i + 1] === "\r" && text[i + 2] === "\n" ? 2 : 1;
      } else if (quote === '"') {
        if (ch === '"') quote = "";
        else if (ch === "\\" && i + 1 < text.length && "\"\\$".indexOf(text[i + 1]) >= 0) word += text[++i];
        else word += ch;
      } else if (ch === "'" || ch === '"') {
        quote = ch;
        open = true;
      } else if (ch === "\\" && i + 1 < text.length) {
        word += text[++i];
        open = true;
      } else if (/\s/.test(ch)) {
        if (open) words.push(word);
        word = "";
        open = false;
      } else {
        word += ch;
        open = true;
      }
    }
    if (open) words.push(word);
    return words;
  }

  function decode(text) {
    try { return decodeURIComponent(text.replace(/\+/g, " ")); } catch (err) { return text; }
  }

  function addPairs(text, into) {
    text.split("&").forEach(function (pair) {
      if (!pair) return;
      var at = pair.indexOf("=");
      into[decode(at < 0 ? pair : pair.slice(0, at))] = at < 0 ? "" : decode(pair.slice(at + 1));
    });
  }

  // "/v1/api/<vendor>/<path>?a=b" in any link, or null. Another website's link is refused.
  function readLink(link) {
    var m = /^(?:https?:\/\/([^\/?#]+))?\/?v1\/api\/([A-Za-z0-9._-]+)\/([^?#\s]*)(?:\?([^#\s]*))?/i.exec(link);
    if (!m || (m[1] && !/(^|\.)apiclay\.com$/i.test(m[1]))) return null;
    var path = m[3].replace(/\/+$/, "");
    if (!path) return null;
    var found = { vendor: m[2].toLowerCase(), path: path, method: "GET", inputs: {}, body: null };
    if (m[4]) addPairs(m[4], found.inputs);
    return found;
  }

  // Reads a cURL command. Headers are skipped, so an API key in the command is never kept.
  function readCurl(text) {
    var words = splitCommand(String(text).trim());
    if (words[0] !== "curl") {
      var plain = readLink(String(text).trim());
      if (plain) dropKeys(plain.inputs);
      return plain;
    }
    var link = "";
    var method = "";
    var data = [];
    var asQuery = false;
    for (var i = 1; i < words.length; i++) {
      var w = words[i];
      var value = null;
      var eq = /^(--[a-z-]+)=([\s\S]*)$/.exec(w);
      if (eq) { w = eq[1]; value = eq[2]; }
      var short = /^-([XdFHuAeboxm])([\s\S]+)$/.exec(w);
      if (short) { w = "-" + short[1]; value = short[2]; }
      var next = function () { return value !== null ? value : words[++i] || ""; };
      if (w === "-X" || w === "--request") method = next().toUpperCase();
      else if (w === "--url") link = next();
      else if (w === "-G" || w === "--get") asQuery = true;
      else if (/^(-d|--data|--data-raw|--data-ascii|--data-binary|--json)$/.test(w)) data.push({ text: next() });
      else if (/^(--data-urlencode|-F|--form|--form-string)$/.test(w)) data.push({ text: next(), plain: true });
      else if (/^(-H|--header|-u|--user|-A|--user-agent|-e|--referer|-b|--cookie|-o|--output|-x|--proxy|-m|--max-time|--connect-timeout|--retry)$/.test(w)) next();
      else if (w[0] !== "-" && !link) link = w;
    }
    var found = readLink(link);
    if (!found) return null;
    var fields = {};
    data.forEach(function (d) {
      var json = null;
      if (!d.plain) { try { json = JSON.parse(d.text); } catch (err) { json = null; } }
      if (json && typeof json === "object" && !Array.isArray(json)) Object.assign(fields, json);
      else if (!d.plain && /^[\s$]*[\[{"]/.test(d.text)) found.unread = true;
      else if (d.plain) {
        var at = d.text.indexOf("=");
        if (at > 0) fields[decode(d.text.slice(0, at))] = d.text.slice(at + 1);
      } else addPairs(d.text, fields);
    });
    found.method = method || (data.length && !asQuery ? "POST" : "GET");
    if (asQuery || found.method === "GET") Object.assign(found.inputs, fields);
    else if (data.length) found.body = fields;
    dropKeys(found.inputs);
    dropKeys(found.body);
    return found;
  }

  // An ApiClay key can also stand in the link or the data. It must not land in a visible, saved input.
  function dropKeys(values) {
    Object.keys(values || {}).forEach(function (name) {
      if (/apiclay_[A-Za-z0-9_-]{8}/.test(JSON.stringify(values[name]))) delete values[name];
    });
  }

  function looksPasted(text) {
    return /^\s*curl\s/.test(text) || /^\s*https?:\/\//i.test(text) || /^\s*\/?v1\/api\//i.test(text);
  }

  function make(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text !== undefined) node.textContent = String(text);
    return node;
  }

  function priceOf(item) {
    var cost = item.pricing && (item.pricing.credits_per_call !== undefined ? item.pricing.credits_per_call : item.pricing.cost_per_request);
    /* translators: %s: number of credits. */
    return cost === undefined || cost === null ? "" : sprintf(__("%s credits a call", "apiclay"), cost);
  }

  // One memory for every picker on the page, so the same words are searched once.
  var searches = Object.create(null);
  var vendors = Object.create(null);
  var lastSearchAt = 0;

  // options: input, search(words) -> results, describe(vendor) -> API,
  // onPick({ vendor, path, method, fields, inputs, body, note }), methods (GET and POST when left out)
  function attach(options) {
    var input = options.input;
    var box = make("div", "ac-picker-menu");
    var note = make("span", "ac-hint ac-picker-note");
    var timer = null;
    var turn = 0;
    var active = -1;
    var rows = [];
    var opened = null;

    box.hidden = true;
    box.id = input.id + "-menu";
    box.setAttribute("role", "listbox");
    note.setAttribute("aria-live", "polite");
    input.setAttribute("role", "combobox");
    input.setAttribute("aria-autocomplete", "list");
    input.setAttribute("aria-expanded", "false");
    input.setAttribute("aria-controls", box.id);
    input.setAttribute("autocomplete", "off");
    // The list opens inside the label, so the label's own words are set as the name of the box.
    if (input.labels && input.labels[0] && input.labels[0].firstChild) {
      input.setAttribute("aria-label", input.labels[0].firstChild.textContent.trim());
    }
    var holder = make("span", "ac-picker");
    input.parentNode.insertBefore(holder, input);
    holder.appendChild(input);
    holder.appendChild(box);
    holder.parentNode.insertBefore(note, holder.nextSibling);

    // Pasting in the box works too, but nobody finds that without a button.
    var row = input.closest ? input.closest("label") : null;
    if (row && row.parentNode) {
      var panel = make("div", "ac-wide ac-curl");
      var openBtn = make("button", "ac-small", __("Paste cURL", "apiclay"));
      var area = make("textarea");
      var useBtn = make("button", "ac-primary", __("Use this command", "apiclay"));
      var inner = make("div", "ac-curl-body");
      openBtn.type = useBtn.type = "button";
      openBtn.setAttribute("aria-expanded", "false");
      area.rows = 4;
      area.placeholder = "curl 'https://apiclay.com/v1/api/...'";
      area.setAttribute("aria-label", __("cURL command", "apiclay"));
      inner.hidden = true;
      inner.appendChild(area);
      inner.appendChild(useBtn);
      panel.appendChild(openBtn);
      panel.appendChild(inner);
      row.parentNode.insertBefore(panel, row.nextSibling);
      var toggle = function (open) {
        inner.hidden = !open;
        openBtn.setAttribute("aria-expanded", open ? "true" : "false");
        if (open) area.focus();
      };
      openBtn.addEventListener("click", function () { toggle(inner.hidden); });
      useBtn.addEventListener("click", function () {
        // The command holds the API key, so it does not stay on the page.
        var text = area.value.trim();
        area.value = "";
        toggle(false);
        clearTimeout(timer);
        usePasted(text);
        input.focus();
      });
    }

    function say(text, isError) {
      note.textContent = text;
      note.className = "ac-hint ac-picker-note" + (isError ? " error" : "");
    }

    function show(open) {
      box.hidden = !open;
      input.setAttribute("aria-expanded", open ? "true" : "false");
      if (!open) { active = -1; input.removeAttribute("aria-activedescendant"); }
    }

    function light(index) {
      active = index;
      rows.forEach(function (row, i) {
        row.node.setAttribute("aria-selected", i === index ? "true" : "false");
        if (i === index) {
          input.setAttribute("aria-activedescendant", row.node.id);
          if (row.node.scrollIntoView) row.node.scrollIntoView({ block: "nearest" });
        }
      });
    }

    function list(head, items, emptyText) {
      box.replaceChildren();
      rows = [];
      active = -1;
      if (head) box.appendChild(head);
      items.forEach(function (item, i) {
        item.node.id = box.id + "-" + i;
        item.node.setAttribute("role", "option");
        item.node.setAttribute("aria-selected", "false");
        item.node.addEventListener("mousedown", function (ev) { ev.preventDefault(); });
        item.node.addEventListener("click", function (ev) { ev.preventDefault(); item.choose(); });
        rows.push(item);
        box.appendChild(item.node);
      });
      if (!items.length) box.appendChild(make("p", "ac-picker-empty", emptyText));
      show(true);
    }

    function waiting(text) {
      box.replaceChildren(make("p", "ac-picker-empty ac-loading", text));
      rows = [];
      show(true);
    }

    var methods = options.methods || ["GET", "POST"];
    function usable(method) {
      if (methods.indexOf(method) >= 0) return true;
      /* translators: 1: method of the route, 2: list of methods. */
      say(sprintf(__("This route uses %1$s. Only these work here: %2$s.", "apiclay"), method, methods.join(", ")), true);
      return false;
    }

    // What a person should know before choosing a route.
    function notesOf(route) {
      return [
        route.proxy === "public" ? __("Needs your own proxy, so it may not work here.", "apiclay") : "",
        route.browser_note || "",
        route.require_approval ? __("Each call waits for your approval on ApiClay.", "apiclay") : ""
      ].filter(Boolean);
    }

    function pick(choice) {
      turn++;
      opened = null;
      input.value = choice.vendor + "/" + choice.path;
      show(false);
      say(choice.note || "");
      options.onPick(choice);
    }

    function showRoutes(api, filter) {
      opened = api;
      var words = (filter || "").toLowerCase().split(/\s+/).filter(Boolean);
      var head = make("div", "ac-picker-head");
      var back = make("button", "ac-small", __("Back", "apiclay"));
      back.type = "button";
      back.addEventListener("mousedown", function (ev) { ev.preventDefault(); });
      back.addEventListener("click", function (ev) { ev.preventDefault(); opened = null; input.value = ""; show(false); say(""); input.focus(); });
      head.appendChild(make("strong", "", api.title || api.vendor));
      head.appendChild(back);
      var routes = (api.routes || []).filter(function (route) {
        var text = ((route.name || "") + " " + route.path + " " + route.method).toLowerCase();
        return route.kind !== "swagger" && words.every(function (word) { return text.indexOf(word) >= 0; });
      });
      if ((api.routes || []).some(function (route) { return route.kind === "swagger"; })) {
        /* translators: %s: name of the API. */
        say(sprintf(__("Type the path after %s/, or paste a cURL command from this API's page.", "apiclay"), api.vendor));
        input.value = api.vendor + "/";
        show(false);
        opened = null;
        return;
      }
      list(head, routes.map(function (route) {
        var node = make("div", "ac-picker-row");
        node.appendChild(make("span", "ac-pill" + (route.method === "POST" ? " ac-post" : " ac-good"), route.method));
        var text = make("span", "ac-picker-text");
        text.appendChild(make("strong", "", route.name || route.path));
        text.appendChild(make("span", "ac-muted", [route.path].concat(notesOf(route)).join(" · ")));
        node.appendChild(text);
        return {
          node: node,
          choose: function () {
            var path = String(route.path || "").replace(/^\/+/, "");
            if (!usable(route.method)) return;
            // The gateway takes a value of the address, such as an ID, as an input with that name.
            var fields = route.method === "POST" && route.body && route.body.fields ? route.body.fields.slice() : (route.query || []).slice();
            (route.path_params || []).forEach(function (part) {
              if (!fields.some(function (f) { return f.name === part.name; })) fields.unshift(part);
            });
            pick({
              vendor: api.vendor, path: path, method: route.method, fields: fields, inputs: {}, body: null,
              note: notesOf(route).join(" "), example: route.example || null
            });
          }
        };
      }), __("No route matches. Clear the box to see all routes.", "apiclay"));
    }

    async function openVendor(vendor) {
      var mine = ++turn;
      clearTimeout(timer);
      input.value = "";
      /* translators: %s: name of the API. */
      waiting(sprintf(__("Loading the routes of %s...", "apiclay"), vendor));
      try {
        var api = vendors[vendor] || (vendors[vendor] = await options.describe(vendor));
        if (mine !== turn) return;
        say(__("Choose a route. Type to filter the list.", "apiclay"));
        showRoutes(api, "");
      } catch (err) {
        if (mine !== turn) return;
        show(false);
        say(err.message, true);
      }
    }

    // The gateway answers in alphabetical order. APIs whose name starts with the words come first here.
    function byName(results, words) {
      function rank(item) {
        var names = [String(item.vendor || "").toLowerCase(), String(item.title || "").toLowerCase()];
        if (names.indexOf(words) >= 0) return 0;
        if (names.some(function (n) { return n.indexOf(words) === 0; })) return 1;
        return names.some(function (n) { return n.indexOf(words) > 0; }) ? 2 : 3;
      }
      return results.slice().sort(function (a, b) { return rank(a) - rank(b); });
    }

    function showResults(found) {
      var results = found.items;
      list(null, results.map(function (item) {
        var node = make("div", "ac-picker-row");
        var text = make("span", "ac-picker-text");
        text.appendChild(make("strong", "", item.title || item.vendor));
        text.appendChild(make("span", "ac-muted", [item.vendor, priceOf(item), item.short_description].filter(Boolean).join(" · ")));
        node.appendChild(text);
        return { node: node, choose: function () { openVendor(item.vendor); } };
      }), __("No API found. Try another word, or paste a cURL command.", "apiclay"));
      if (found.more) box.appendChild(make("p", "ac-picker-empty", __("There are more. Type more letters to find the right one.", "apiclay")));
    }

    async function search(words) {
      var mine = ++turn;
      try {
        if (!searches[words]) {
          lastSearchAt = Date.now();
          waiting(__("Searching...", "apiclay"));
          var answer = await options.search(words);
          searches[words] = { items: byName(answer.results || [], words), more: Boolean(answer.truncated) };
        }
        if (mine === turn) showResults(searches[words]);
      } catch (err) {
        if (mine !== turn) return;
        show(false);
        say(err.message, true);
      }
    }

    function usePasted(text) {
      var found = readCurl(text);
      if (!found) {
        say(__("This is not an ApiClay call. Copy the cURL command from an API's page on ApiClay.", "apiclay"), true);
        return;
      }
      if (!usable(found.method)) return;
      if (found.unread) {
        say(__("The data in this cURL command could not be read. Search for the API here and fill in its inputs.", "apiclay"), true);
        return;
      }
      found.fields = [];
      found.note = __("Read from your cURL command. Its headers, with your API key, were not kept.", "apiclay");
      if (!/^\s*curl\s/.test(text)) found.note = __("Read from your link.", "apiclay");
      pick(found);
    }

    // A one-line box drops line ends, so the pasted text is read before the box gets it.
    input.addEventListener("paste", function (ev) {
      var text = ev.clipboardData ? ev.clipboardData.getData("text") : "";
      if (!looksPasted(text)) return;
      ev.preventDefault();
      clearTimeout(timer);
      usePasted(text);
    });

    input.addEventListener("input", function () {
      var text = input.value.trim();
      clearTimeout(timer);
      if (opened) { showRoutes(opened, text); return; }
      turn++;
      say("");
      if (looksPasted(text)) { if (/^curl\s/.test(text)) usePasted(text); return; }
      if (/apiclay_[a-z0-9]/i.test(text)) {
        show(false);
        say(__("This looks like an API key, so it was not searched.", "apiclay"), true);
        return;
      }
      if (text.length < MIN_CHARS || text.indexOf("/") >= 0) { show(false); return; }
      var words = text.toLowerCase().replace(/\s+/g, " ");
      if (searches[words]) { search(words); return; }
      timer = setTimeout(function () { search(words); }, Math.max(TYPING_PAUSE_MS, lastSearchAt + SEARCH_EVERY_MS - Date.now()));
    });

    input.addEventListener("keydown", function (ev) {
      if (box.hidden) return;
      if (ev.key === "Escape") { ev.preventDefault(); show(false); }
      else if (ev.key === "ArrowDown" && rows.length) { ev.preventDefault(); light((active + 1) % rows.length); }
      else if (ev.key === "ArrowUp" && rows.length) { ev.preventDefault(); light(active > 0 ? active - 1 : rows.length - 1); }
      else if (ev.key === "Enter" && rows.length) { ev.preventDefault(); rows[active < 0 ? 0 : active].choose(); }
    });
    input.addEventListener("focus", function () { if (opened) showRoutes(opened, input.value.trim()); });
    input.addEventListener("blur", function () { setTimeout(function () { if (document.activeElement !== input) show(false); }, 150); });
  }

  root.ApiClayPicker = { attach: attach, readCurl: readCurl };
})(window);
