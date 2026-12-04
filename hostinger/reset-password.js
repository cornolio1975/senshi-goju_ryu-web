(() => {
  const request = document.getElementById('request');
  const confirm = document.getElementById('confirm');
  const status = document.getElementById('status');
  const token = location.hash.slice(1) || history.state?.resetToken;
  if (token) {
    request.hidden = true;
    confirm.hidden = false;
    history.replaceState({resetToken: token}, '', location.pathname);
  }

  async function submit(form, action) {
    const button = form.querySelector('button');
    button.disabled = true;
    status.textContent = '';
    try {
      const sessionResponse = await fetch('api.php?session=1', {cache: 'no-store'});
      const session = await sessionResponse.json();
      if (!sessionResponse.ok || !session.csrf) throw new Error('Could not connect. Try again.');
      const fields = new FormData(form);
      fields.set('csrf', session.csrf);
      fields.set('action', action);
      if (form === confirm) fields.set('token', token);
      const response = await fetch('api.php', {method: 'POST', body: fields});
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.error || 'Could not complete the request.');
      form.reset();
      if (form === confirm) {
        history.replaceState(null, '', location.pathname);
        form.hidden = true;
        status.textContent = 'Password updated. Return to administrator sign in to use your new password.';
      } else {
        status.textContent = 'If this is the configured recovery email, check your inbox for a reset link. The link expires in 30 minutes.';
      }
    } catch (error) {
      status.textContent = error.message;
    } finally {
      button.disabled = false;
    }
  }

  request.addEventListener('submit', event => {
    event.preventDefault();
    void submit(request, 'request_password_reset');
  });

  confirm.addEventListener('submit', event => {
    event.preventDefault();
    if (document.getElementById('password').value !== document.getElementById('repeat').value) {
      status.textContent = 'The passwords do not match.';
      return;
    }
    void submit(confirm, 'confirm_password_reset');
  });
})();
