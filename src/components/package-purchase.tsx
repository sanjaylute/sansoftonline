'use client';

import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { ArrowUpRight, Building2, Check, CreditCard, LoaderCircle, X } from 'lucide-react';
import { apiUrl } from '@/lib/api-url';

declare global {
  interface Window {
    Razorpay?: new (options: Record<string, unknown>) => { open: () => void; on: (event: string, callback: (response: Record<string, unknown>) => void) => void };
    paypal?: { Buttons: (options: Record<string, unknown>) => { render: (target: HTMLElement) => Promise<void> } };
  }
}

type Props = { packageName: string; price: string; service: string; custom?: boolean };
type CheckoutContext = { paypalClientId?: string; isIndianCustomer?: boolean; ipCountry?: string | null };
type IndiaQuote = { originalUsdAmount: number; exchangeRate: number; conversionMarkupPercent: number; finalInrAmount: number; currency: 'INR' };

const api = apiUrl;
const countryCodes = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW'.split(' ');

function checkoutError(error: unknown) {
  const message = error instanceof Error ? error.message : '';
  if (error instanceof TypeError || /load failed|failed to fetch|networkerror/i.test(message)) return 'Cannot reach the Laravel checkout API. Please try again shortly.';
  return message || 'Unable to start checkout.';
}

function loadScript(src: string) {
  return new Promise<boolean>((resolve) => {
    const found = document.querySelector<HTMLScriptElement>(`script[src="${src}"]`);
    if (found?.dataset.loaded === 'true') return resolve(true);
    const script = found || document.createElement('script');
    script.src = src; script.async = true;
    script.onload = () => { script.dataset.loaded = 'true'; resolve(true); };
    script.onerror = () => resolve(false);
    if (!found) document.body.appendChild(script);
  });
}

function inr(amount: number) {
  return new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', minimumFractionDigits: 2 }).format(amount);
}

export function PackagePurchase({ packageName, price, service, custom = false }: Props) {
  const [open, setOpen] = useState(false);
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [billingCountry, setBillingCountry] = useState('');
  const [context, setContext] = useState<CheckoutContext | null>(null);
  const [gateway, setGateway] = useState<'razorpay' | 'paypal'>('razorpay');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [success, setSuccess] = useState('');
  const [customAmount, setCustomAmount] = useState('');
  const [comments, setComments] = useState('');
  const [indiaQuote, setIndiaQuote] = useState<IndiaQuote | null>(null);
  const paypalCreateOrderFailed = useRef(false);
  const countryNames = useMemo(() => {
    const names = new Intl.DisplayNames(['en'], { type: 'region' });
    return countryCodes.map((code) => ({ code, name: names.of(code) || code })).sort((a, b) => a.name.localeCompare(b.name));
  }, []);
  const indianCheckout = context?.isIndianCustomer === true || billingCountry === 'IN';
  const amount = customAmount ? `$${customAmount}` : price;
  const orderDetails = { package: service, tier: packageName, name, email, billingCountry, ...(custom ? { customAmount: Number(customAmount), comments } : {}) };

  async function reportFailure(gatewayName: 'razorpay' | 'paypal', orderId: string | undefined, reason: string) {
    if (!orderId) return;
    try { await fetch(`${api}/payments/failure`, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ gateway: gatewayName, orderId, reason }) }); } catch { /* Keep the provider's error visible. */ }
  }

  useEffect(() => {
    if (!open) return;
    let cancelled = false;
    fetch(`${api}/payments/config`).then((response) => response.json()).then((data) => {
      if (cancelled) return;
      setContext(data);
      if (!billingCountry && data.ipCountry) setBillingCountry(data.ipCountry);
      if (data.isIndianCustomer) setGateway('razorpay');
    }).catch(() => { if (!cancelled) setContext({}); });
    return () => { cancelled = true; };
  }, [open, billingCountry]);

  useEffect(() => {
    if (!open || !indianCheckout || !billingCountry || (custom && !Number(customAmount))) { setIndiaQuote(null); return; }
    const controller = new AbortController();
    setIndiaQuote(null);
    fetch(`${api}/payments/quote`, {
      method: 'POST', signal: controller.signal, headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ package: service, tier: packageName, billingCountry, ...(custom ? { customAmount: Number(customAmount) } : {}) }),
    }).then(async (response) => {
      const data = await response.json();
      if (!response.ok) throw new Error(data.message || 'Could not calculate the INR payment amount.');
      if (!controller.signal.aborted) { setIndiaQuote(data); setError(''); }
    }).catch((reason) => {
      if (!controller.signal.aborted) setError(checkoutError(reason));
    });
    return () => controller.abort();
  }, [open, indianCheckout, billingCountry, custom, customAmount, service, packageName]);

  useEffect(() => {
    if (!open || gateway !== 'paypal' || indianCheckout) return;
    let cancelled = false;
    (async () => {
      const paypalClientId = context?.paypalClientId;
      if (!paypalClientId) { if (!cancelled) setError('PayPal is not configured yet. Please contact Sansoft to purchase this package.'); return; }
      const loaded = await loadScript(`https://www.paypal.com/sdk/js?client-id=${encodeURIComponent(paypalClientId)}&currency=USD&intent=capture`);
      if (!loaded || cancelled || !window.paypal) { if (!cancelled) setError('PayPal could not be loaded. Please try again.'); return; }
      const target = document.getElementById('paypal-buttons');
      if (!target) return;
      target.replaceChildren();
      let activeOrderId: string | undefined;
      await window.paypal.Buttons({
        createOrder: async () => {
          setError(''); setBusy(true); paypalCreateOrderFailed.current = false;
          try {
            if (!name.trim()) throw new Error('Enter your name before choosing PayPal.');
            if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim())) throw new Error('Enter a valid email address before choosing PayPal.');
            if (!billingCountry) throw new Error('Select your billing country before choosing PayPal.');
            if (custom && (!customAmount || !comments.trim())) throw new Error('Enter the custom amount and service details before paying.');
            const response = await fetch(`${api}/payments/paypal/order`, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(orderDetails) });
            const data = await response.json(); if (!response.ok) throw new Error(data.message || 'Could not start PayPal checkout.');
            activeOrderId = data.orderId; return data.orderId;
          } catch (reason) { paypalCreateOrderFailed.current = true; setError(checkoutError(reason)); throw reason; }
          finally { setBusy(false); }
        },
        onApprove: async (data: { orderID: string }) => {
          setBusy(true);
          try {
            const response = await fetch(`${api}/payments/paypal/capture`, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ orderId: data.orderID }) });
            const result = await response.json(); if (!response.ok) throw new Error(result.message || 'Payment confirmation failed.');
            setSuccess('Payment received. Sansoft will contact you shortly to begin your package.');
          } catch (reason) { await reportFailure('paypal', activeOrderId, reason instanceof Error ? reason.message : 'PayPal payment confirmation failed.'); setError(checkoutError(reason)); }
          finally { setBusy(false); }
        },
        onCancel: (data: { orderID?: string }) => { void reportFailure('paypal', data.orderID || activeOrderId, 'Checkout was cancelled before payment.'); },
        onError: () => { if (!paypalCreateOrderFailed.current) setError('PayPal could not complete the payment. Please try again.'); void reportFailure('paypal', activeOrderId, 'PayPal could not complete the payment.'); },
      }).render(target);
    })();
    return () => { cancelled = true; };
  }, [open, gateway, indianCheckout, context?.paypalClientId, packageName, service, name, email, billingCountry, custom, customAmount, comments]);

  async function payRazorpay(event: FormEvent<HTMLFormElement>) {
    event.preventDefault(); setError(''); setSuccess(''); setBusy(true);
    try {
      if (!billingCountry) throw new Error('Select your billing country before continuing.');
      if (indianCheckout && !indiaQuote) throw new Error('The final INR amount is still being calculated. Please wait a moment and try again.');
      const loaded = await loadScript('https://checkout.razorpay.com/v1/checkout.js');
      if (!loaded) throw new Error('Razorpay checkout could not be loaded.');
      const response = await fetch(`${api}/payments/razorpay/order`, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(orderDetails) });
      const order = await response.json(); if (!response.ok) throw new Error(order.message || 'Could not start Razorpay checkout.');
      if (!window.Razorpay) throw new Error('Razorpay checkout could not be loaded.');
      const checkout = new window.Razorpay({ key: order.key, amount: order.amount, currency: order.currency, name: 'Sansoft', description: `${service} · ${packageName}`, order_id: order.orderId, prefill: { name, email }, theme: { color: '#f57a00' }, handler: async (result: Record<string, string>) => {
        const verified = await fetch(`${api}/payments/razorpay/verify`, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(result) });
        const confirmation = await verified.json();
        if (!verified.ok) { await reportFailure('razorpay', order.orderId, confirmation.message || 'Payment verification failed.'); setError(confirmation.message || 'Payment verification failed.'); return; }
        setSuccess('Payment received. Sansoft will contact you shortly to begin your package.');
      } });
      checkout.on('payment.failed', (response) => { const details = response.error as { description?: string } | undefined; void reportFailure('razorpay', order.orderId, details?.description || 'Razorpay payment failed.'); });
      checkout.open();
    } catch (reason) { setError(checkoutError(reason)); }
    finally { setBusy(false); }
  }

  const displayedAmount = indianCheckout ? (indiaQuote ? `${inr(indiaQuote.finalInrAmount)} INR` : 'Calculating INR…') : `${custom ? amount : price} USD`;

  return <>
    <button type="button" className="package-plan-cta package-purchase-trigger" onClick={() => { setOpen(true); setError(''); setSuccess(''); }}> {custom ? 'Continue to secure payment' : 'Purchase this package'} <ArrowUpRight size={17}/></button>
    {open && <div className="purchase-backdrop" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) setOpen(false); }}><section className="purchase-modal" role="dialog" aria-modal="true" aria-labelledby="purchase-title"><button className="purchase-close" aria-label="Close payment window" onClick={() => setOpen(false)}><X size={20}/></button>
      {success ? <div className="purchase-success"><span><Check size={24}/></span><h2 id="purchase-title">Thank you.</h2><p>{success}</p><button onClick={() => setOpen(false)}>Close</button></div> : <>
        <span className="package-kicker"><i/>SECURE CHECKOUT</span><h2 id="purchase-title"><span>Purchase</span> {packageName}</h2><p className="purchase-summary">{service} <span>package</span> <strong>{displayedAmount}</strong></p>
        <form onSubmit={payRazorpay} className="purchase-form"><label>Your name<input required autoComplete="name" value={name} onChange={(event) => setName(event.target.value)}/></label><label>Email address<input required type="email" autoComplete="email" value={email} onChange={(event) => setEmail(event.target.value)}/></label>
          <label>Billing country<select required autoComplete="country" value={billingCountry} onChange={(event) => { setBillingCountry(event.target.value); setError(''); if (event.target.value === 'IN') setGateway('razorpay'); }}><option value="">Select your billing country</option>{countryNames.map((country) => <option key={country.code} value={country.code}>{country.name}</option>)}</select></label>
          {custom && <><label>Custom amount (USD)<input required type="number" min="1" max="100000" step="1" inputMode="numeric" value={customAmount} onChange={(event) => setCustomAmount(event.target.value)}/></label><label>Service details / comments<textarea required maxLength={2000} value={comments} onChange={(event) => setComments(event.target.value)} placeholder="Tell us what this payment is for."/></label></>}
          {indianCheckout && <div className="purchase-conversion" aria-live="polite">{indiaQuote ? <><strong>Final payable: {inr(indiaQuote.finalInrAmount)} INR</strong><span>USD {indiaQuote.originalUsdAmount.toFixed(2)} × {indiaQuote.exchangeRate.toFixed(4)} + {indiaQuote.conversionMarkupPercent.toFixed(2)}% conversion markup</span></> : <span>Checking the current USD to INR conversion rate…</span>}</div>}
          <div className={`purchase-gateway-choice${indianCheckout ? ' purchase-gateway-single' : ''}`}><button type="button" className={gateway === 'razorpay' ? 'selected' : ''} onClick={() => { setGateway('razorpay'); setError(''); }}>Razorpay <small>{indianCheckout ? 'Pay securely in INR' : 'Cards, UPI & more'}</small></button>{!indianCheckout && <button type="button" className={gateway === 'paypal' ? 'selected' : ''} onClick={() => { setGateway('paypal'); setError(''); }}>PayPal <small>Pay securely with PayPal</small></button>}</div>
          <div className="purchase-methods" aria-label="Accepted payment methods: cards, UPI, and bank payments"><CreditCard size={17}/><Building2 size={17}/><span>{indianCheckout ? 'Cards, UPI, netbanking & more' : 'Cards, UPI & more'}</span></div>
          {gateway === 'razorpay' ? <button className="purchase-pay" disabled={busy || (indianCheckout && !indiaQuote)}>{busy && <LoaderCircle size={17} className="purchase-spinner"/>}Continue to Razorpay <ArrowUpRight size={17}/></button> : <div id="paypal-buttons"/>}
        </form>{busy && gateway === 'paypal' && <p className="purchase-loading">Preparing secure checkout…</p>}{error && <p className="purchase-error" role="alert">{error}</p>}<p className="purchase-legal">Payments are processed securely by the selected payment provider.</p>
      </>}
    </section></div>}
  </>;
}
