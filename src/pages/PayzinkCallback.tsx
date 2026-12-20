import React, { useCallback, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import {
  AlertCircle,
  CheckCircle,
  Clock,
  Lock,
  RefreshCw,
  XCircle,
} from 'lucide-react';

interface PayzinkStatusResponse {
  success: boolean;
  order_id?: string;
  merchant_order_ref?: string;
  reference?: string;
  status?:
    | 'pending'
    | 'authorised'
    | 'completed'
    | 'failed'
    | 'cancelled'
    | 'partially_refunded'
    | 'refunded'
    | 'reversed'
    | 'not_found';
  state?: string;
  amount?: number;
  currency?: string;
  source_flow?: string;
  status_message?: string | null;
  error?: string;
}

const PayzinkCallback: React.FC = () => {
  const [searchParams] = useSearchParams();
  const [status, setStatus] = useState<string>('loading');
  const [details, setDetails] = useState<PayzinkStatusResponse | null>(null);
  const [errorMsg, setErrorMsg] = useState<string>('');
  const [pollCount, setPollCount] = useState<number>(0);

  const reference = searchParams.get('ref') || searchParams.get('reference') || '';
  const orderRef = searchParams.get('order') || searchParams.get('order_id') || '';

  const checkStatus = useCallback(
    async (manual = false) => {
      if (!reference && !orderRef) {
        setStatus('error');
        setErrorMsg('Missing payment reference. Please check your order email or contact support.');
        return;
      }

      if (manual) {
        setStatus('loading');
      }
      setErrorMsg('');

      try {
        const params = new URLSearchParams();
        if (reference) params.set('ref', reference);
        if (orderRef) params.set('order', orderRef);

        const response = await fetch(`/api/payzink/status?${params.toString()}`, {
          method: 'GET',
          headers: { Accept: 'application/json' },
        });
        const data: PayzinkStatusResponse = await response.json();

        if (!response.ok || !data.success) {
          setStatus(data.status === 'not_found' ? 'not_found' : 'error');
          setErrorMsg(data.error || 'Unable to verify payment status right now.');
          return;
        }

        setDetails(data);
        setStatus(data.status || 'pending');
      } catch {
        setStatus('error');
        setErrorMsg('Network error while verifying your payment status. Please try again.');
      }
    },
    [reference, orderRef]
  );

  useEffect(() => {
    checkStatus(false);
  }, [checkStatus]);

  // Poll gently while pending (up to 4 retries) so async webhooks can arrive without trusting redirect params
  useEffect(() => {
    if (status !== 'pending' || pollCount >= 4) return;
    const timer = window.setTimeout(() => {
      setPollCount((c) => c + 1);
      checkStatus(false);
    }, 4000);
    return () => window.clearTimeout(timer);
  }, [status, pollCount, checkStatus]);

  const getView = () => {
    switch (status) {
      case 'completed':
        return {
          wrap: 'bg-green-100',
          icon: <CheckCircle className="w-8 h-8 text-green-600" />,
          title: 'Payment Confirmed',
          desc: 'Your payment has been verified and confirmed by Payzink. Thank you for your order!',
          badge: 'bg-green-50 border-green-200 text-green-800',
        };
      case 'authorised':
        return {
          wrap: 'bg-blue-100',
          icon: <Clock className="w-8 h-8 text-blue-600" />,
          title: 'Payment Authorised',
          desc: 'Your payment has been authorised and funds are reserved. Your order will be finalised once captured.',
          badge: 'bg-blue-50 border-blue-200 text-blue-800',
        };
      case 'pending':
        return {
          wrap: 'bg-yellow-100',
          icon: <Clock className="w-8 h-8 text-yellow-600" />,
          title: 'Payment Pending Verification',
          desc: 'We are waiting for final confirmation from Payzink. Returning to this page does not confirm payment automatically.',
          badge: 'bg-yellow-50 border-yellow-200 text-yellow-800',
        };
      case 'cancelled':
        return {
          wrap: 'bg-gray-100',
          icon: <AlertCircle className="w-8 h-8 text-gray-600" />,
          title: 'Payment Cancelled',
          desc: 'Your Payzink payment was cancelled. No charge was completed.',
          badge: 'bg-gray-50 border-gray-200 text-gray-700',
        };
      case 'refunded':
      case 'partially_refunded':
      case 'reversed':
        return {
          wrap: 'bg-blue-100',
          icon: <AlertCircle className="w-8 h-8 text-blue-600" />,
          title:
            status === 'partially_refunded'
              ? 'Payment Partially Refunded'
              : status === 'reversed'
              ? 'Payment Reversed'
              : 'Payment Refunded',
          desc: 'This transaction has been updated according to the latest verified Payzink event.',
          badge: 'bg-blue-50 border-blue-200 text-blue-800',
        };
      case 'failed':
        return {
          wrap: 'bg-red-100',
          icon: <XCircle className="w-8 h-8 text-red-600" />,
          title: 'Payment Failed',
          desc:
            details?.status_message ||
            'Your payment was declined or could not be completed. Please try again with another card or payment method.',
          badge: 'bg-red-50 border-red-200 text-red-800',
        };
      case 'not_found':
        return {
          wrap: 'bg-red-100',
          icon: <AlertCircle className="w-8 h-8 text-red-600" />,
          title: 'Order Not Found',
          desc: errorMsg || 'We could not locate a matching Payzink transaction for this link.',
          badge: 'bg-red-50 border-red-200 text-red-800',
        };
      case 'error':
        return {
          wrap: 'bg-red-100',
          icon: <AlertCircle className="w-8 h-8 text-red-600" />,
          title: 'Verification Error',
          desc:
            errorMsg ||
            'We could not verify your payment status right now. Do not assume payment succeeded until confirmed.',
          badge: 'bg-red-50 border-red-200 text-red-800',
        };
      default:
        return {
          wrap: 'bg-gray-100',
          icon: <div className="animate-spin rounded-full h-8 w-8 border-b-2 border-brand-accent" />,
          title: 'Verifying Your Payment...',
          desc: 'Please wait while we securely verify your transaction status directly with Payzink.',
          badge: 'bg-gray-50 border-gray-200 text-gray-700',
        };
    }
  };

  const view = getView();

  return (
    <div className="min-h-screen bg-gray-50 flex items-center justify-center p-4">
      <div className="max-w-md w-full bg-white rounded-lg shadow-lg p-8 text-center">
        <div className={`w-16 h-16 ${view.wrap} rounded-full flex items-center justify-center mx-auto mb-6`}>
          {view.icon}
        </div>
        <h1 className="text-2xl font-bold text-gray-900 mb-2">{view.title}</h1>
        <p className="text-sm text-gray-600 mb-6">{view.desc}</p>

        {details && (
          <div className={`border rounded-lg p-4 mb-6 text-left text-sm space-y-2 ${view.badge}`}>
            {details.order_id && (
              <div className="flex justify-between gap-3">
                <span className="font-medium">Order ID:</span>
                <span className="font-mono text-xs break-all">{details.order_id}</span>
              </div>
            )}
            {details.reference && (
              <div className="flex justify-between gap-3">
                <span className="font-medium">Reference:</span>
                <span className="font-mono text-xs break-all">{details.reference}</span>
              </div>
            )}
            {details.amount !== undefined && (
              <div className="flex justify-between gap-3">
                <span className="font-medium">Amount:</span>
                <span className="font-semibold">
                  {Number(details.amount).toFixed(2)} {details.currency}
                </span>
              </div>
            )}
            <div className="flex justify-between gap-3">
              <span className="font-medium">Status:</span>
              <span className="font-semibold uppercase text-xs">{details.status}</span>
            </div>
          </div>
        )}

        <div className="flex flex-col gap-3">
          {(status === 'pending' || status === 'error' || status === 'authorised') && (
            <button
              type="button"
              onClick={() => checkStatus(true)}
              className="w-full bg-brand-accent hover:bg-yellow-400 text-brand-dark font-semibold py-3 px-4 rounded-lg transition-colors flex items-center justify-center gap-2"
            >
              <RefreshCw className="w-4 h-4" />
              <span>Check Status Again</span>
            </button>
          )}

          {status === 'completed' && (
            <Link
              to={details?.source_flow === 'checkout' ? '/dashboard' : '/'}
              className="w-full bg-brand-dark text-white font-semibold py-3 px-4 rounded-lg transition-colors"
            >
              {details?.source_flow === 'checkout' ? 'Go to Dashboard' : 'Return to Home'}
            </Link>
          )}

          {(status === 'failed' || status === 'cancelled') && (
            <Link
              to={details?.source_flow === 'checkout' ? '/checkout' : '/private-checkout'}
              className="w-full bg-brand-accent hover:bg-yellow-400 text-brand-dark font-semibold py-3 px-4 rounded-lg transition-colors"
            >
              Try Payment Again
            </Link>
          )}

          {status !== 'completed' && (
            <Link
              to="/"
              className="w-full border border-gray-300 text-gray-700 hover:bg-gray-50 font-medium py-3 px-4 rounded-lg transition-colors"
            >
              Return to Home
            </Link>
          )}
        </div>

        <p className="text-xs text-gray-400 mt-6 flex items-center justify-center gap-2">
          <Lock className="w-4 h-4" />
          <span>Verified securely via Payzink server-side confirmation</span>
        </p>
      </div>
    </div>
  );
};

export default PayzinkCallback;
