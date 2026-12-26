(function () {
    // Initialize the same colour picker on either supported appearance form.
    function init() {
        const panel = document.getElementById('fcpf-customer-appearance') ||
            document.querySelector('.fcpf-shortcode-appearance-form');
        if (!panel || panel.dataset.pickerReady) return;

        const form = panel.closest('form');
        const dialog = form.querySelector('#fcpf-ca-picker');
        if (!dialog) return;
        panel.dataset.pickerReady = '1';

        const toggle = form.elements.custom_colors;
        const normalize = value => {
            value = value.trim();
            return /^#?[0-9a-f]{6}$/i.test(value)
                ? '#' + value.replace(/^#/, '').toUpperCase()
                : null;
        };
        const valid = value => /^#[0-9a-f]{6}$/i.test(value);
        function sync() {
            panel.hidden = !toggle.checked;
            panel.querySelectorAll('input').forEach(input => input.disabled = panel.hidden);
        }
        toggle.addEventListener('change', sync);

        const canvas = dialog.querySelector('canvas');
        const ctx = canvas.getContext('2d');
        const hue = dialog.querySelector('[type=range]');
        const hex = dialog.querySelector('[data-hex]');
        const preview = dialog.querySelector('[data-preview]');
        const apply = dialog.querySelector('[data-apply]');
        let target, h = 0, s = 0, v = 0;

        // Draw the saturation/value plane and indicate the selected colour.
        function draw() {
            ctx.fillStyle = `hsl(${h},100%,50%)`;
            ctx.fillRect(0, 0, 320, 180);
            let gradient = ctx.createLinearGradient(0, 0, 320, 0);
            gradient.addColorStop(0, 'white');
            gradient.addColorStop(1, 'transparent');
            ctx.fillStyle = gradient;
            ctx.fillRect(0, 0, 320, 180);

            gradient = ctx.createLinearGradient(0, 0, 0, 180);
            gradient.addColorStop(0, 'transparent');
            gradient.addColorStop(1, 'black');
            ctx.fillStyle = gradient;
            ctx.fillRect(0, 0, 320, 180);

            ctx.beginPath();
            ctx.arc(
                Math.min(315, Math.max(5, s * 320)),
                Math.min(175, Math.max(5, (1 - v) * 180)),
                5, 0, Math.PI * 2
            );
            ctx.strokeStyle = 'white';
            ctx.lineWidth = 2;
            ctx.stroke();
            hue.value = h;
            preview.style.setProperty('--swatch', hex.value);
            apply.disabled = !valid(hex.value);
        }

        // Convert the selected hexadecimal RGB colour to HSV.
        function fromHex(value) {
            const r = parseInt(value.slice(1, 3), 16) / 255;
            const g = parseInt(value.slice(3, 5), 16) / 255;
            const b = parseInt(value.slice(5, 7), 16) / 255;
            v = Math.max(r, g, b);
            const delta = v - Math.min(r, g, b);
            s = v ? delta / v : 0;
            h = delta ? 60 * ((v === r ? (g - b) / delta :
                v === g ? (b - r) / delta + 2 : (r - g) / delta + 4) + 6) % 360 : 0;
            hex.value = value;
            draw();
        }

        // Convert HSV back to RGB whenever the canvas or hue changes.
        function update() {
            const channel = n => {
                const k = (n + h / 60) % 6;
                return Math.round(255 * (v - v * s * Math.max(0, Math.min(k, 4 - k, 1))))
                    .toString(16).padStart(2, '0');
            };
            hex.value = '#' + channel(5) + channel(3) + channel(1);
            draw();
        }

        function pick(event) {
            const rect = canvas.getBoundingClientRect();
            s = Math.max(0, Math.min(1, (event.clientX - rect.left) / rect.width));
            v = 1 - Math.max(0, Math.min(1, (event.clientY - rect.top) / rect.height));
            update();
        }

        canvas.addEventListener('pointerdown', event => {
            canvas.setPointerCapture(event.pointerId);
            pick(event);
        });
        canvas.addEventListener('pointermove', event => {
            if (canvas.hasPointerCapture(event.pointerId)) pick(event);
        });
        canvas.addEventListener('keydown', event => {
            if (!['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) return;
            event.preventDefault();
            s = Math.max(0, Math.min(1, s + (event.key === 'ArrowRight' ? .02 :
                event.key === 'ArrowLeft' ? -.02 : 0)));
            v = Math.max(0, Math.min(1, v + (event.key === 'ArrowUp' ? .02 :
                event.key === 'ArrowDown' ? -.02 : 0)));
            update();
        });
        hue.addEventListener('input', () => {
            h = +hue.value;
            update();
        });
        hex.addEventListener('input', () => {
            const normalized = normalize(hex.value);
            if (normalized) fromHex(normalized);
            else apply.disabled = true;
        });

        function swatch(input) {
            if (valid(input.value)) {
                input.previousElementSibling.style.setProperty('--swatch', input.value);
                input.dataset.lastValid = input.value;
            }
        }

        dialog.addEventListener('keydown', event => {
            if (event.key === 'Enter' && event.target.matches('[data-hex]')) {
                event.preventDefault();
                if (valid(hex.value)) apply.click();
            }
        });
        panel.querySelectorAll('[data-fcpf-color-picker]').forEach(button => {
            const input = button.nextElementSibling;
            swatch(input);
            button.addEventListener('click', () => {
                target = input;
                fromHex(valid(input.value) ? input.value : input.dataset.default);
                dialog.showModal();
            });
            input.addEventListener('input', () => {
                const normalized = normalize(input.value);
                if (normalized) {
                    input.value = normalized;
                    swatch(input);
                }
            });
        });

        dialog.querySelectorAll('[data-cancel]').forEach(button => {
            button.addEventListener('click', () => dialog.close());
        });
        apply.addEventListener('click', () => {
            if (valid(hex.value) && target) {
                target.value = hex.value;
                swatch(target);
                dialog.close();
            }
        });
        panel.querySelector('#fcpf-appearance-reset').addEventListener('click', () => {
            panel.querySelectorAll('[data-default]').forEach(input => {
                input.value = input.dataset.default;
                swatch(input);
            });
        });
        sync();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
    document.addEventListener('fcpf:page-changed', init);
})();
