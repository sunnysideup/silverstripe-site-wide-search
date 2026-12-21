/**
 * Turns the "Search" item in the CMS menu into a search field.
 *
 * The menu item keeps its normal markup (li > a > span.menu__icon + span.text), so it looks and
 * collapses like the other items. Only the text (label) is replaced by the search field.
 */
document.addEventListener('DOMContentLoaded', () => {
  const FIND_URL = '/admin/find/'
  const MIN_KEYWORD_LENGTH = 2

  const menuItem = document.getElementById(
    'Menu-Sunnysideup-SiteWideSearch-Admin-SearchAdmin'
  )
  const securityID =
    window.ss && window.ss.config && window.ss.config['SecurityID']
  const link = menuItem && menuItem.querySelector('a')
  const label = link && link.querySelector('.text')
  if (!securityID || !label) {
    return
  }

  const form = document.createElement('form')
  form.setAttribute('method', 'post')
  form.setAttribute('action', FIND_URL + 'EditForm')
  form.classList.add('sunny-side-up-quick-search-form')

  const input = document.createElement('input')
  input.setAttribute('type', 'text')
  input.setAttribute('name', 'Keywords')
  input.setAttribute('placeholder', 'Search Site Wide...')
  input.setAttribute('id', 'QuickSearchKeyword' + securityID)
  input.setAttribute('autocomplete', 'off')
  input.setAttribute('aria-label', 'Search Site Wide')
  input.setAttribute('aria-keyshortcuts', '/ Control+K Meta+K')
  input.setAttribute('title', 'Press / or Ctrl+K to jump to this field')

  const hiddenInput = document.createElement('input')
  hiddenInput.setAttribute('type', 'hidden')
  hiddenInput.setAttribute('name', 'SecurityID')
  hiddenInput.setAttribute('value', securityID)

  // Visual hint for the keyboard shortcut (hidden by CSS on focus, when typing and when collapsed)
  const shortcutHint = document.createElement('kbd')
  shortcutHint.setAttribute('class', 'quick-search-shortcut')
  shortcutHint.setAttribute('aria-hidden', 'true')
  shortcutHint.textContent = '/'

  form.append(input, hiddenInput, shortcutHint)

  // The label was aria-hidden, as the link has its own aria-label. The field must not be hidden.
  label.removeAttribute('aria-hidden')
  label.replaceChildren(form)

  /**
   * With keywords: run the search. Without: open the search page.
   */
  const goSearch = () => {
    if (input.value.trim().length < MIN_KEYWORD_LENGTH) {
      window.location.href = FIND_URL
    } else {
      form.submit()
    }
  }

  form.addEventListener('submit', (e) => {
    e.preventDefault()
    goSearch()
  })

  /**
   * The CMS has a delegated click handler on ".cms-menu__list li a" (silverstripe/admin
   * LeftAndMain.Menu.js) that cancels the click and navigates to the link's href.
   * Stop clicks here, so we can decide what a click means:
   * - the field: just type (no navigation, so focus is kept)
   * - the icon: search, or open the search page when the field is empty
   * - anywhere else on the row: jump into the field
   * Modified clicks (new tab) keep their normal behaviour.
   */
  link.addEventListener('click', (e) => {
    if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey) {
      return
    }
    e.stopPropagation()
    e.preventDefault()
    if (e.target.closest('.menu__icon')) {
      goSearch()
    } else {
      input.focus()
    }
  })

  // Light up the whole row while it is being used.
  input.addEventListener('focus', () => link.classList.add('is-searching'))
  input.addEventListener('blur', () => link.classList.remove('is-searching'))

  input.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      input.value = ''
      input.blur()
    }
  })

  /**
   * Focus the search field with "/" (when not already typing somewhere) or Ctrl/Cmd+K.
   */
  document.addEventListener('keydown', (e) => {
    const isCtrlK =
      (e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 'k'
    const target = e.target
    const isTyping =
      target &&
      (target.isContentEditable ||
        ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))
    const isSlash =
      e.key === '/' && !e.ctrlKey && !e.metaKey && !e.altKey && !isTyping
    if ((isCtrlK || isSlash) && input.offsetParent !== null) {
      e.preventDefault()
      input.focus()
      input.select()
    }
  })
})

/**
 * Asks "are you sure?" before a find and replace is submitted. The CMS form is loaded with ajax,
 * so this listens on the document rather than on the button.
 */
document.addEventListener(
  'click',
  (e) => {
    const button = e.target.closest && e.target.closest('.site-wide-search-replace-action')
    if (!button) {
      return
    }
    const form = button.form
    const read = (name) => {
      const field = form && form.querySelector('[name="' + name + '"]')
      return field ? field.value : ''
    }
    const tick = form && form.querySelector('input[name="ApplyReplace"]')
    const find = read('Keywords').trim()
    const replaceWith = read('ReplaceWith')
    let problem = ''
    if (!tick || !tick.checked) {
      problem = 'Please tick "Run replace" first.'
    } else if (find === '') {
      problem = 'Please enter the keyword(s) to find.'
    }
    if (problem) {
      e.preventDefault()
      e.stopImmediatePropagation()
      window.alert(problem)
      return
    }
    const message =
      'Are you sure?\n\nThis will replace every match of\n\n    "' + find + '"\n\nwith\n\n    "' +
      replaceWith + '"' +
      (replaceWith === '' ? ' (nothing - the text will be deleted)' : '') +
      '\n\nin the selected content. It cannot be undone. Have you made a backup?'
    if (!window.confirm(message)) {
      e.preventDefault()
      e.stopImmediatePropagation()
    }
  },
  true
)
