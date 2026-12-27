# Подсветка кода

Статьи подсвечиваются локальным [Prism.js](https://prismjs.com/) без CDN. На странице статьи также работают
нумерация строк и кнопка копирования, а в админке код вставляется и редактируется через плагин TinyMCE
`codesample`.

## Состав и расположение

```
public/assets/vendors/prismjs/
├── LICENSE
├── README.md
├── prism-bundle.min.js
├── components/                 # исходные компоненты Prism
└── plugins/line-numbers/
    ├── prism-line-numbers.min.js
    └── prism-line-numbers.min.css
public/assets/css/prism-theme.css
public/assets/js/prism-article.js
```

- Версия Prism — **1.30.0**, лицензия MIT.
- В сборку входят языки: `markup` (HTML/XML), `css`, `clike`, `javascript`, `typescript`, `jsx`, `tsx`,
  `php`, `sql`, `c`, `cpp` (C++), `csharp` (C#), `python`, `bash`, `json`, `yaml`, `markdown`, `nginx`,
  `docker`, `git`, `ini`, `http`, `diff`.
- `prism-bundle.min.js` — один файл, собранный из `components/` в порядке зависимостей. Команда пересборки
  и порядок компонентов описаны в `public/assets/vendors/prismjs/README.md`.

## Публичная страница статьи

`templates/pages/post.html.twig` подключает только на странице статьи:

- в `{% block styles %}` — CSS плагина нумерации строк и `prism-theme.css`;
- в `{% block scripts %}` с `defer` — bundle Prism, плагин `line-numbers` и `prism-article.js`.

На главной, в блоге, категориях и тегах Prism не загружается.

`prism-article.js`:

- оборачивает каждый блок кода в `<div class="code-block">`;
- добавляет класс `line-numbers`, включает нумерацию строк;
- добавляет кнопку «Копировать» с состояниями «Скопировано» / «Не удалось» и fallback через
  `document.execCommand('copy')` для не-HTTPS-окружений;
- копирует только текст `<code>`, без номеров строк;
- поддерживает старую разметку, где язык указан на `<code>` (`<pre><code class="language-php">`), и
  «сырые» классы известных языков (`<pre><code class="sql">`).

Для неизвестного языка токены не создаются, но блок остаётся читаемым: `language-text` обрабатывается
Prism как обычный текст без ошибок в консоли.

## Редактор TinyMCE

В `templates/pages/admin/articles/form.html.twig` Prism bundle подключается до TinyMCE. В
`public/assets/js/article-editor.js`:

- `codesample` добавлен в `plugins` и `toolbar` (на узких экранах кнопка доступна в меню дополнительных
  инструментов);
- `codesample_global_prismjs: true` — редактор использует локальный Prism, а не встроенную ограниченную сборку
  плагина;
- `codesample_languages` содержит те же языки, что и frontend-сборка, плюс «Plain text»;
- `content_css: ['default', '<assets_base>/assets/css/prism-theme.css']` — блок кода подсвечивается прямо в
  iframe редактора, при этом стандартные стили TinyMCE сохраняются.

Диалог плагина локализован штатным языковым пакетом TinyMCE (`langs/ru.js`):

- заголовок «Добавить/Изменить пример кода»;
- поля «Язык» и «Просмотр кода»;
- кнопки «Отменить» и «Сохранить».

При сохранении статьи TinyMCE приводит блок к виду:

```html
<pre class="language-php"><code>&lt;?php
echo 'hello';
</code></pre>
```

Текст внутри `<code>` экранируется плагином. На сайте Prism читает такую разметку и подсвечивает её.
Редактирование существующего блока — двойной клик по нему или кнопка «Добавить/Изменить пример кода».

### Нормализация старой разметки

До инициализации редактора `article-editor.js` переносит класс языка с `<code>` на `<pre>`:

```html
<!-- было -->
<pre><code class="language-php">...</code></pre>

<!-- стало в редакторе и при следующем сохранении -->
<pre class="language-php"><code>...</code></pre>
```

Также поддерживаются «сырые» классы известных языков (`class="sql"`). Нормализация выполняется в браузере,
без миграции базы: изменения закрепляются только при сохранении статьи. На публичной странице подсветка
работает и со старой разметкой.

## Добавление языка

1. Скачайте `components/prism-<lang>.min.js` той же версии Prism в `public/assets/vendors/prismjs/components/`.
2. Добавьте язык в цикл пересборки после его зависимостей и пересоберите `prism-bundle.min.js` по инструкции
   из `public/assets/vendors/prismjs/README.md`.
3. Добавьте язык в массив `codeSampleLanguages` в `public/assets/js/article-editor.js`.
4. Обновите этот файл.

## Проверка

- Статья с кодом: в консоли нет ошибок, у блоков есть `.token`, `.line-numbers-rows`, кнопка `.code-copy`;
  число строк нумерации совпадает с числом строк кода.
- Кнопка копирования копирует текст без номеров строк (проверить через `navigator.clipboard` или fallback).
- Светлая и тёмная темы: фон блока остаётся тёмным, рамка меняется вместе с `--border`.
- Мобильная ширина: страница не получает горизонтальный скролл, длинные строки прокручиваются внутри `<pre>`.
- `language-text`: токенов нет, текст сохраняется, ошибок в консоли нет.
- Главная и `/blog`: скрипты Prism и `prism-theme.css` не подключаются.
- Админка: кнопка `codesample` открывает диалог, список языков полный, код подсвечивается в iframe;
  `tinymce.get('content').getContent()` возвращает `<pre class="language-*"><code>...</code></pre>`.
- Старая статья: после открытия формы класс языка оказывается на `<pre>`, старый блок распознаётся как
  code sample и сохраняется в новом формате.
