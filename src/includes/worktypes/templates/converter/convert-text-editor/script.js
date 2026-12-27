(function () {
  const initTextEditorConverter = () => {
    const root = document.querySelector('[data-poff-text-editor-converter], .poff-text-editor-converter');
    if (!root) {
      return;
    }

    const host = root.querySelector('[data-poff-text-editor-host]');
    const fallback = root.querySelector('[data-poff-text-editor-fallback]');
    const status = root.querySelector('[data-poff-text-editor-status]');
    if (!(host instanceof HTMLElement) || !(fallback instanceof HTMLTextAreaElement)) {
      return;
    }

    const aceSources = [
      'https://cdn.jsdelivr.net/npm/ace-builds@1.43.4/src-min-noconflict/ace.js',
      'https://cdnjs.cloudflare.com/ajax/libs/ace/1.43.4/ace.js',
    ];
    let editor = null;
    let settled = false;
    const extension = String(root.dataset.sourceExtension || '').toLowerCase();
    const mime = String(root.dataset.sourceMime || '').toLowerCase();
    const converterFormat = String(root.dataset.converterFormat || '').toLowerCase();

    const resolveEffectiveFormat = () => {
      if (converterFormat && converterFormat !== 'source') {
        return converterFormat;
      }
      if (extension) {
        return extension;
      }
      if (mime === 'application/json') {
        return 'json';
      }
      if (mime === 'text/markdown') {
        return 'md';
      }
      if (mime === 'text/html') {
        return 'html';
      }
      if (mime === 'text/css') {
        return 'css';
      }
      if (mime === 'application/javascript') {
        return 'js';
      }
      return 'txt';
    };

    const effectiveFormat = resolveEffectiveFormat();
    const markdown = extension === 'md' || extension === 'markdown';
    const isJsonSource = !markdown && effectiveFormat === 'json';

    const resolveAceMode = () => {
      if (markdown) return 'ace/mode/markdown';
      if (effectiveFormat === 'json') {
        return 'ace/mode/json';
      }
      if (effectiveFormat === 'md' || effectiveFormat === 'markdown') {
        return 'ace/mode/markdown';
      }
      if (effectiveFormat === 'html' || effectiveFormat === 'htm') {
        return 'ace/mode/html';
      }
      if (effectiveFormat === 'css') {
        return 'ace/mode/css';
      }
      if (effectiveFormat === 'js' || effectiveFormat === 'mjs' || effectiveFormat === 'cjs' || effectiveFormat === 'javascript') {
        return 'ace/mode/javascript';
      }
      if (effectiveFormat === 'rtf') {
        return 'ace/mode/text';
      }
      return 'ace/mode/text';
    };

    const updateStatus = (message) => {
      if (status instanceof HTMLElement) {
        status.textContent = message;
      }
    };

    const formatFallbackContent = () => {
      if (!isJsonSource) {
        return;
      }
      try {
        const parsed = JSON.parse(fallback.value);
        fallback.value = JSON.stringify(parsed, null, 2);
      } catch {
        // Keep invalid JSON editable exactly as-is.
      }
    };

    const currentValue = () => {
      if (editor && typeof editor.getValue === 'function') {
        return editor.getValue();
      }
      return fallback.value;
    };

    const preview = root.querySelector('[data-markdown-preview]');
    const body = root.querySelector('[data-markdown-body]');
    const message = root.querySelector('[data-markdown-status]');
    let timer;
    let active;
    const schedulePreview = () => {
      clearTimeout(timer);
      active?.abort();
      const controller = new AbortController();
      active = controller;
      message.textContent = 'Updating…';
      timer = setTimeout(async () => {
        if (!root.isConnected) return;
        const path = root.dataset.sourcePath;
        const content = currentValue();
        const { signal } = controller;
        try {
          if (new Blob([content]).size > 262144) {
            body.replaceChildren();
            message.textContent = 'Preview limited to 256 KiB.';
            return;
          }
          // The standalone viewer uses the same Node session as the editor.
          const response = window.poffPreviewMarkdown
            ? await window.poffPreviewMarkdown(path, content, signal)
            : await fetch(new URL('?edit=markdown-preview', window.location.href), {
              method: 'POST', credentials: 'same-origin', redirect: 'error', signal,
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({ path, content }),
            });
          const data = await response.json();
          if (signal.aborted || !root.isConnected) return;
          if (!response.ok || typeof data.html !== 'string') throw new Error();
          body.innerHTML = data.html;
          // Following a link must leave the unsaved editor open.
          body.querySelectorAll('a[href]').forEach(link => {
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
          });
          message.textContent = '';
        } catch {
          if (signal.aborted || !root.isConnected) return;
          body.replaceChildren();
          message.textContent = 'Preview unavailable. Your draft is still editable.';
        }
      }, 200);
    };
    if (markdown && preview && body && message) {
      preview.hidden = false;
      root.dataset.markdown = 'true';
      fallback.addEventListener('input', schedulePreview);
      schedulePreview();
    }

    const payloadProvider = ({ converter = {} } = {}) => ({
      converter: {
        ...converter,
      },
      editor: {
        content: currentValue(),
        editorKind: editor ? 'ace-cdn' : 'textarea-fallback',
      },
    });
    window.poffConverterPayloadProvider = payloadProvider;
    root.__poffConverterPayloadProvider = payloadProvider;
    root.dataset.poffConverterProvider = 'true';
    try {
      if (window.top && window.top !== window) {
        window.top.poffConverterPayloadProvider = payloadProvider;
      }
    } catch (error) {
      // Ignore cross-window registration failures and keep the local provider.
    }

    formatFallbackContent();
    root.dataset.editorFallbackReady = 'true';
    updateStatus(isJsonSource ? 'Textarea editor active. JSON formatted.' : 'Textarea editor active.');

    const attachEditor = () => {
      if (!window.ace || typeof window.ace.edit !== 'function') {
        updateStatus('Editor unavailable. Textarea fallback is active.');
        return false;
      }

      root.dataset.editorReady = 'true';
      editor = window.ace.edit(host);
      editor.setTheme('ace/theme/monokai');
      editor.session.setMode(resolveAceMode());
      editor.session.setUseWrapMode(true);
      editor.setValue(fallback.value || '', -1);
      if (root.dataset.markdown === 'true') editor.session.on('change', schedulePreview);
      editor.setOptions({
        fontSize: '14px',
        showPrintMargin: false,
        useSoftTabs: true,
        tabSize: 2,
      });
      updateStatus('Editor ready. Convert uses the selected Converter Work.');
      return true;
    };

    if (window.ace && typeof window.ace.edit === 'function') {
      attachEditor();
      return;
    }

    const loadAce = (index) => {
      if (index >= aceSources.length) {
        settled = true;
        updateStatus('CDN editor unavailable. Textarea fallback is active.');
        return;
      }

      updateStatus(index === 0 ? 'Textarea editor active. Loading Ace upgrade...' : 'Textarea editor active. Trying backup editor CDN...');
      const script = document.createElement('script');
      script.src = aceSources[index];
      script.async = true;
      let timeoutId = window.setTimeout(() => {
        if (settled) {
          return;
        }
        script.remove();
        loadAce(index + 1);
      }, 5000);

      script.onload = () => {
        window.clearTimeout(timeoutId);
        if (settled) {
          return;
        }
        settled = attachEditor();
        if (!settled) {
          loadAce(index + 1);
        }
      };
      script.onerror = () => {
        window.clearTimeout(timeoutId);
        if (!settled) {
          loadAce(index + 1);
        }
      };
      document.head.appendChild(script);
    };

    loadAce(0);
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initTextEditorConverter, { once: true });
    return;
  }

  initTextEditorConverter();
})();
