<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Mybili · 登录</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }

        :root {
            --brand: #a855f7;
            --brand-2: #ec4899;
            --ink: #1f2937;
            --muted: #9ca3af;
        }

        body {
            min-height: 100vh;
            display: flex; align-items: center; justify-content: center;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', 'PingFang SC', 'Microsoft YaHei', sans-serif;
            background: linear-gradient(135deg, #5b21b6 0%, #7c3aed 45%, #db2777 100%);
            padding: 16px;
            overflow: hidden;
        }

        /* 背景漂浮光斑（纯 CSS 动画，无外部依赖） */
        .blob { position: fixed; border-radius: 50%; filter: blur(60px); opacity: .45; pointer-events: none; }
        .blob-1 { width: 420px; height: 420px; background: #a855f7; top: -120px; left: -100px; animation: drift1 16s ease-in-out infinite; }
        .blob-2 { width: 380px; height: 380px; background: #ec4899; bottom: -140px; right: -80px; animation: drift2 19s ease-in-out infinite; }
        .blob-3 { width: 260px; height: 260px; background: #60a5fa; bottom: 10%; left: 8%; animation: drift1 22s ease-in-out infinite reverse; }
        @keyframes drift1 { 0%,100% { transform: translate(0,0) scale(1); } 50% { transform: translate(40px,30px) scale(1.08); } }
        @keyframes drift2 { 0%,100% { transform: translate(0,0) scale(1); } 50% { transform: translate(-36px,-24px) scale(1.1); } }

        .card {
            position: relative; z-index: 1;
            width: 100%; max-width: 400px;
            background: rgba(255, 255, 255, 0.92);
            backdrop-filter: blur(22px) saturate(160%);
            -webkit-backdrop-filter: blur(22px) saturate(160%);
            border: 1px solid rgba(255, 255, 255, 0.55);
            border-radius: 24px;
            box-shadow: 0 24px 70px rgba(76, 29, 149, 0.35);
            padding: 40px 34px 34px;
            animation: rise .45s cubic-bezier(.2,.8,.2,1) both;
        }
        @keyframes rise { from { opacity: 0; transform: translateY(18px) scale(.98); } to { opacity: 1; transform: none; } }
        .card.shake { animation: shake .45s ease; }
        @keyframes shake {
            10%, 90% { transform: translateX(-2px); }
            20%, 80% { transform: translateX(4px); }
            30%, 50%, 70% { transform: translateX(-7px); }
            40%, 60% { transform: translateX(7px); }
        }
        .logo {
            width: 60px; height: 60px; border-radius: 18px; margin: 0 auto 16px;
            background: linear-gradient(135deg, var(--brand), var(--brand-2));
            display: flex; align-items: center; justify-content: center;
            box-shadow: 0 12px 28px rgba(168, 85, 247, 0.4);
        }
        .logo svg { width: 32px; height: 32px; }

        h1 { font-size: 22px; text-align: center; color: var(--ink); letter-spacing: .5px; }
        .sub { text-align: center; color: var(--muted); font-size: 13px; margin: 8px 0 26px; }

        label { display: block; font-size: 13px; font-weight: 600; color: #374151; margin-bottom: 8px; }

        .field { position: relative; }
        .field input {
            width: 100%; padding: 13px 46px 13px 15px;
            border: 1.5px solid #e5e7eb; border-radius: 14px;
            font-size: 15px; outline: none; color: var(--ink);
            background: #fff;
            transition: border-color .2s, box-shadow .2s;
        }
        .field input:focus {
            border-color: var(--brand);
            box-shadow: 0 0 0 4px rgba(168, 85, 247, 0.14);
        }
        .toggle {
            position: absolute; right: 8px; top: 50%; transform: translateY(-50%);
            width: 34px; height: 34px; border: none; border-radius: 10px;
            background: transparent; color: #9ca3af; cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            transition: background .15s, color .15s;
        }
        .toggle:hover { background: #f3f4f6; color: #4b5563; }
        .toggle svg { width: 20px; height: 20px; }

        .caps {
            margin-top: 8px; font-size: 12px; color: #b45309;
            background: #fffbeb; border: 1px solid #fde68a;
            border-radius: 10px; padding: 7px 10px; display: none;
        }
        .caps.show { display: block; }

        button[type="submit"] {
            width: 100%; margin-top: 22px; padding: 14px;
            border: none; border-radius: 14px;
            background: linear-gradient(135deg, var(--brand), var(--brand-2));
            color: #fff; font-size: 15.5px; font-weight: 600; letter-spacing: 4px;
            cursor: pointer;
            box-shadow: 0 14px 30px rgba(168, 85, 247, 0.35);
            transition: transform .15s, box-shadow .15s, opacity .15s;
        }
        button[type="submit"]:hover:not(:disabled) { transform: translateY(-2px); box-shadow: 0 18px 38px rgba(168, 85, 247, 0.45); }
        button[type="submit"]:active:not(:disabled) { transform: translateY(0); }
        button[type="submit"]:disabled { opacity: .7; cursor: wait; }

        .spinner {
            display: none; width: 18px; height: 18px; margin-right: 8px;
            border: 2.5px solid rgba(255,255,255,.4); border-top-color: #fff;
            border-radius: 50%; animation: spin .7s linear infinite;
            vertical-align: -4px;
        }
        .loading .spinner { display: inline-block; }
        @keyframes spin { to { transform: rotate(360deg); } }

        .error {
            margin-top: 16px; padding: 12px 14px;
            background: #fef2f2; border: 1px solid #fecaca;
            color: #b91c1c; border-radius: 12px; font-size: 13px;
            display: flex; align-items: center; gap: 8px;
            animation: rise .3s ease both;
        }
        .error svg { width: 18px; height: 18px; flex: none; }

        .foot { margin-top: 22px; text-align: center; color: #c4b5fd; font-size: 12px; }
    </style>
</head>
<body>
    <div class="blob blob-1"></div>
    <div class="blob blob-2"></div>
    <div class="blob blob-3"></div>

    <div class="card" id="card">
        <div class="logo">
            <svg viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="2" y="5" width="20" height="14" rx="3"></rect>
                <path d="M7 3l2 2M17 3l-2 2"></path>
                <path d="M10 10.5v3l3-1.5-3-1.5z" fill="#fff" stroke="none"></path>
            </svg>
        </div>
        <h1>Mybili</h1>
        <p class="sub">请输入访问密码以继续</p>

        <form method="POST" action="{{ $action ?? '/auth/login' }}" id="loginForm">
            @csrf
            <label for="password">访问密码</label>
            <div class="field">
                <input id="password" name="password" type="password"
                       autocomplete="current-password" required autofocus
                       autocapitalize="off" autocorrect="off" spellcheck="false"
                       placeholder="请输入密码">
                <button type="button" class="toggle" id="toggle" aria-label="显示/隐藏密码" title="显示/隐藏密码">
                    <svg id="eyeOpen" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"></path>
                        <circle cx="12" cy="12" r="3"></circle>
                    </svg>
                    <svg id="eyeOff" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none">
                        <path d="M17.94 17.94A10.07 10.07 0 0112 20c-7 0-11-8-11-8a18.45 18.45 0 015.06-5.94"></path>
                        <path d="M9.9 4.24A9.12 9.12 0 0112 4c7 0 11 8 11 8a18.5 18.5 0 01-2.16 3.19"></path>
                        <path d="M14.12 14.12a3 3 0 11-4.24-4.24"></path>
                        <path d="M1 1l22 22"></path>
                    </svg>
                </button>
            </div>
            <div class="caps" id="caps">大写锁定已开启</div>

            <button type="submit" id="submitBtn">
                <span class="spinner"></span><span id="btnText">登 录</span>
            </button>
        </form>

        @if ($error ?? false)
            <div class="error" id="errorBox">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"></circle>
                    <path d="M12 8v4M12 16h.01"></path>
                </svg>
                <span>密码不正确，请重试。</span>
            </div>
        @endif

        <p class="foot">Mybili · 你的 NAS 视频收藏库</p>
    </div>

    <script>
        (function () {
            var input = document.getElementById('password');
            var toggle = document.getElementById('toggle');
            var eyeOpen = document.getElementById('eyeOpen');
            var eyeOff = document.getElementById('eyeOff');
            var caps = document.getElementById('caps');
            var form = document.getElementById('loginForm');
            var btn = document.getElementById('submitBtn');
            var card = document.getElementById('card');

            // 密码可见切换
            toggle.addEventListener('click', function () {
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                eyeOpen.style.display = show ? 'none' : '';
                eyeOff.style.display = show ? '' : 'none';
                input.focus();
            });

            // 大写锁定提示
            input.addEventListener('keyup', checkCaps);
            input.addEventListener('keydown', checkCaps);
            input.addEventListener('blur', function () { caps.classList.remove('show'); });
            function checkCaps(e) {
                if (typeof e.getModifierState !== 'function') return;
                caps.classList.toggle('show', e.getModifierState('CapsLock'));
            }

            // 提交防重复 + loading 状态
            form.addEventListener('submit', function () {
                if (btn.disabled) return;
                btn.disabled = true;
                btn.classList.add('loading');
                document.getElementById('btnText').textContent = '验证中…';
            });

            // 错误提示入场抖动
            if (document.getElementById('errorBox')) {
                card.classList.add('shake');
                card.addEventListener('animationend', function () { card.classList.remove('shake'); });
            }
        })();
    </script>
</body>
</html>