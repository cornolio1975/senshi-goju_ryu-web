(() => {
  const root = document.getElementById('root');
  const showLink = () => {
    const form = root.querySelector('form.login-form');
    if (!form || form.querySelector('[data-password-recovery]')) return;

    const link = document.createElement('a');
    link.dataset.passwordRecovery = '';
    link.href = 'reset-password.html';
    link.textContent = 'Forgot password?';
    form.append(link);
  };

  new MutationObserver(showLink).observe(root, { childList: true, subtree: true });
  showLink();
})();
