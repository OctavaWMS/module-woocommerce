/** Both WooCommerce admin buttons call this directly from the click handler. */
window.octavawmsOpenPanel = async function (cfg) {
  // A slow store-ownership check can outlast the browser's popup allowance.
  const tab = window.open('about:blank', '_blank');
  if (tab) tab.opener = null;

  try {
    const response = await fetch(cfg.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      redirect: 'error',
      cache: 'no-store',
      body: new URLSearchParams({
        action: 'octavawms_panel_login_url',
        security: String(cfg.panelLoginNonce || ''),
      }),
    });
    const result = await response.json();
    if (!response.ok || !result?.success || !result.data?.loginUrl) {
      throw new Error(cfg.strings.panelLoginError || cfg.strings.error);
    }

    // A blocked popup should still let the merchant sign in on this tab.
    if (tab && tab.closed) return;
    const target = tab || window;
    const link = target.document.createElement('a');
    link.href = result.data.loginUrl;
    link.rel = 'noopener noreferrer';
    link.referrerPolicy = 'no-referrer';
    link.click();
  } catch (error) {
    if (tab && !tab.closed) tab.close();
    throw error;
  }
};
