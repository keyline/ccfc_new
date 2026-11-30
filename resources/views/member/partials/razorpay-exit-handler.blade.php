// A successful checkout must not be reported as an exit.
let paymentCompleted = false;
const paymentSuccessHandler = options.handler;
options.handler = function(response) {
    paymentCompleted = true;
    paymentSuccessHandler(response);
};
options.modal = {
    ondismiss: async function() {
        if (paymentCompleted) return;
        try {
            const result = await fetch("{{ route('member.razorpay.dismiss') }}", {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': "{{ csrf_token() }}"
                },
                body: JSON.stringify({order_id: data.order_id}),
                keepalive: true
            });
            if (!result.ok || result.redirected) throw new Error('Unable to record checkout exit.');
            await result.json();
        } catch (error) {
            console.error('Razorpay checkout exit:', error);
            alert('Unable to confirm the payment status. Please check your payment history before trying again.');
        } finally {
            el.checked = false;
            payNowButton.style.display = '';
        }
    }
};
