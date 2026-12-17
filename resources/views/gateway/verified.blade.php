<span class="badge {{ $payment->isPaid() ? 'ok' : 'wait' }}">{{ $payment->isPaid() ? 'تایید شده' : 'تایید نشده' }}</span>
