# Prism.js 1.30.0

Локальная сборка Prism.js для подсветки кода на странице статьи и в редакторе TinyMCE.

- Версия: **1.30.0**
- Лицензия: MIT (`LICENSE`)
- Источник: `https://cdn.jsdelivr.net/npm/prismjs@1.30.0/`

## Состав сборки

`prism-bundle.min.js` собран из `components/` в следующем порядке:

1. `prism-core.min.js`
2. `prism-markup.min.js`
3. `prism-css.min.js`
4. `prism-clike.min.js`
5. `prism-javascript.min.js`
6. `prism-typescript.min.js`
7. `prism-jsx.min.js`
8. `prism-tsx.min.js`
9. `prism-markup-templating.min.js`
10. `prism-php.min.js`
11. `prism-sql.min.js`
12. `prism-c.min.js`
13. `prism-cpp.min.js`
14. `prism-csharp.min.js`
15. `prism-python.min.js`
16. `prism-bash.min.js`
17. `prism-json.min.js`
18. `prism-yaml.min.js`
19. `prism-markdown.min.js`
20. `prism-nginx.min.js`
21. `prism-docker.min.js`
22. `prism-git.min.js`
23. `prism-ini.min.js`
24. `prism-http.min.js`
25. `prism-diff.min.js`

Плагин нумерации строк: `plugins/line-numbers/`.

## Пересборка

Компоненты скачаны с jsDelivr и лежат в `components/`. Пересобрать bundle:

```bash
cd public/assets/vendors/prismjs
{
  cat components/prism-core.min.js
  for lang in markup css clike javascript typescript jsx tsx markup-templating \
      php sql c cpp csharp python bash json yaml markdown nginx docker git ini http diff; do
    printf '\n;\n'
    cat "components/prism-$lang.min.js"
  done
} > prism-bundle.min.js
```

Порядок важен: `javascript` требует `clike`, `typescript` — `javascript`, `jsx` — `markup` и
`javascript`, `tsx` — `jsx` и `typescript`, `php` — `markup-templating`, `markdown` — `markup`,
`c` — `clike`, `cpp` — `c`, `csharp` — `clike`; `python` независим.

## Добавление языка

1. Скачайте `components/prism-<lang>.min.js` из той же версии Prism.
2. Добавьте язык в цикл пересборки после его зависимостей.
3. Добавьте язык в `codesample_languages` в `public/assets/js/article-editor.js`.
4. Обновите этот файл и `docs/code-highlighting.md`.
