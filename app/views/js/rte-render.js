// 编辑区只给文本范围着色，预览和只读正文才替换节点。
const assets = new Map();
const version = new URL(import.meta.url).search;
let diagramNumber = 0;

function loadAsset(file) {
  if (assets.has(file)) return assets.get(file);
  const pending = new Promise((resolve, reject) => {
    const css = file.endsWith(".css");
    const el = document.createElement(css ? "link" : "script");
    const url = new URL("vendor/rte/" + file + version, import.meta.url);
    if (css) {
      el.rel = "stylesheet";
      el.href = url;
    } else {
      el.src = url;
      el.dataset.manual = ""; // 禁用 Prism 全页自动扫描。
    }
    el.onload = () => {
      if (file === "mermaid.min.js") {
        window.mermaid.initialize({
          startOnLoad: false, securityLevel: "sandbox", suppressErrorRendering: true,
          theme: document.documentElement.classList.contains("dark") ? "dark" : "default",
        });
      }
      resolve();
    };
    el.onerror = () => {
      assets.delete(file);
      el.remove();
      reject(new Error(file));
    };
    document.head.appendChild(el);
  });
  assets.set(file, pending);
  return pending;
}

function language(code) {
  const classes = code.className + " " + (code.parentElement.tagName === "PRE" ? code.parentElement.className : "");
  const lang = classes.match(/(?:^|\s)(?:language|lang)-([\w.+-]+)/i)?.[1].toLowerCase();
  if (code.classList.contains("rte-math") || ["math", "latex", "tex"].includes(lang)) return "math";
  if (["txt", "text", "plain", "plaintext"].includes(lang)) return;
  if (lang === "c++") return "cpp";
  if (lang) return lang === "shell" ? "bash" : lang;

  // 仅推断有明显语法特征的无标记代码，不给源码补写语言。
  const sample = code.textContent.slice(0, 4096).trimStart();
  if (/<\?php\b|\$\w+\s*(?:->|=(?!=))[^;\n]*;/.test(sample)) return "php";
  if (/^<(?:!doctype|[a-z][\w:-]*[\s>])/i.test(sample)) return "markup";
  if (/^\{\s*"[^"\n]+"\s*:|^\[\s*\{\s*"/.test(sample)) return "json";
  if (/^\s*(?:server\s*\{|location\s+\S+|proxy_pass\s+|server_name\s+|listen\s+\d+)/m.test(sample)) return "nginx";
  if (/^\s*(?:#!.*\b(?:ba|z)?sh\b|export\s+\w+=|(?:sudo|curl|wget|echo|git|npm|apt|chmod|systemctl|docker|ls|cd|mkdir|grep|cat)\s+)/m.test(sample)) return "bash";
  if (/^(?:select\s+|insert\s+into\b|update\s+\S+\s+set\b|delete\s+from\b|create\s+table\b)/i.test(sample)) return "sql";
  if (/^\s*(?:(?:async\s+)?def\s+\w+\(|from\s+\S+\s+import\b|import\s+\w+\s*$|print\()/m.test(sample)) return "python";
  if (/\b(?:const|let|var)\s+[\w$]+\s*=|\bfunction\s+\w*\s*\(|\b(?:console\.|alert\()|=>/.test(sample)) return "javascript";
  if (/^[.#\w-]+\s*\{\s*[\w-]+\s*:/.test(sample)) return "css";
}

function codeBlocks(root) {
  return Array.from(root.querySelectorAll("pre"), pre => pre.querySelector(":scope > code") || pre);
}

async function grammar(lang) {
  await loadAsset("prism.min.js");
  const syntax = window.Prism.languages;
  if (Object.hasOwn(syntax, lang) && typeof syntax[lang] === "object") return syntax[lang];
}

// CSS 高亮不写入 contenteditable，保留光标、撤销栈和纯文本代码。
export function watchCode(root) {
  const painted = new Map();
  let timer;
  function clear(code) {
    for (const [group, range] of painted.get(code)) group.delete(range);
    painted.delete(code);
  }
  async function paint(code) {
    const lang = language(code);
    if (!lang || lang === "math" || lang === "mermaid") return;
    const syntax = await grammar(lang);
    if (!syntax || !root.contains(code) || !root.isConnected || painted.has(code) || !observer) return;
    const ranges = [];
    painted.set(code, ranges);
    const walker = document.createTreeWalker(code, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
      const node = walker.currentNode;
      let offset = 0;
      for (const token of window.Prism.tokenize(node.data, syntax)) {
        const start = offset;
        offset += token.length;
        if (!token.type) continue;
        const name = "rte-" + token.type;
        if (!CSS.highlights.has(name)) CSS.highlights.set(name, new Highlight());
        const group = CSS.highlights.get(name);
        const range = new StaticRange({startContainer: node, startOffset: start, endContainer: node, endOffset: offset});
        group.add(range);
        ranges.push([group, range]);
      }
    }
  }
  function refresh() {
    for (const code of painted.keys()) if (!root.contains(code)) clear(code);
    const blocks = codeBlocks(root);
    Promise.allSettled(blocks.filter(code => !painted.has(code)).map(paint));
  }
  let observer = new MutationObserver(records => {
    for (const {target} of records) {
      const code = (target.nodeType === 1 ? target : target.parentElement)?.closest("code, pre");
      if (painted.has(code)) clear(code);
      if (code?.parentElement?.tagName === "PRE" && painted.has(code.parentElement)) clear(code.parentElement);
    }
    clearTimeout(timer);
    timer = setTimeout(refresh, 120);
  });
  observer.observe(root, { childList: true, subtree: true, characterData: true });
  refresh();
  return () => {
    observer?.disconnect();
    observer = null;
    clearTimeout(timer);
    for (const code of painted.keys()) clear(code);
  };
}

async function renderCode(code) {
  const text = code.querySelector("br") ? code.innerText : code.textContent;
  const lang = language(code);
  if (!text || !code.isConnected) return;
  const block = code.parentElement.tagName === "PRE";
  if (code.closest(".rte-readonly") && (lang === "math" || lang === "mermaid")) return;
  if (lang === "math") {
    await Promise.all([loadAsset("katex.min.js"), loadAsset("katex.min.css")]);
    const output = document.createElement(block ? "div" : "span");
    output.className = block ? "rte-equation" : "rte-formula";
    window.katex.render(text, output, {
      displayMode: block, trust: false, maxSize: 20, maxExpand: 1000, throwOnError: true,
    });
    if (code.isConnected) (block ? code.parentElement : code).replaceWith(output);
    return;
  }
  if (lang === "mermaid") {
    // 配置由站点统一控制，不接受正文覆盖渲染配置。
    if (/^\s*---|%%\s*\{/.test(text)) return;
    await loadAsset("mermaid.min.js");
    if (!code.isConnected) return;
    const { svg } = await window.mermaid.render("rteDiagram" + (++diagramNumber), text);
    const template = document.createElement("template");
    template.innerHTML = svg;
    const frame = template.content.querySelector("iframe[sandbox]");
    if (!frame || !code.isConnected) return;
    frame.sandbox = "";
    frame.title = "Mermaid";
    frame.className = "rte-diagram";
    (block ? code.parentElement : code).replaceWith(frame);
    return;
  }
  if (!lang) return;
  const syntax = await grammar(lang);
  if (code.isConnected && syntax) code.innerHTML = window.Prism.highlight(text, syntax, lang);
}

export function renderMarkdown(root) {
  const nodes = [...codeBlocks(root), ...root.querySelectorAll(":not(pre) > code.rte-math")];
  // 单个公式或图表错误时原文仍然可见，其余块独立渲染。
  return Promise.allSettled(nodes.map(renderCode));
}

// 公开正文只对代码着色，保留原有链接、图片等富文本节点。
for (const root of document.querySelectorAll(".rte-readonly")) {
  if (root.closest(".rte-content[contenteditable], .rte-preview-body, .rte-readonly .rte-readonly")) continue;
  for (const code of codeBlocks(root)) {
    if (!code.querySelector(":not(br, span)")) renderCode(code).catch(error => console.warn("[WellRTE] Code", error));
  }
}
