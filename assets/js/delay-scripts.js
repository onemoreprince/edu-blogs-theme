/* Runs delayed scripts, in page order, on the first interaction or after a timeout. */
(function () {
    var events = ['pointerdown', 'touchstart', 'keydown', 'wheel', 'scroll', 'mousemove'];
    var timer = setTimeout(start, document.currentScript.dataset.timeout * 1000);

    events.forEach(function (name) {
        window.addEventListener(name, start, { passive: true, capture: true });
    });

    function start() {
        clearTimeout(timer);
        events.forEach(function (name) {
            window.removeEventListener(name, start, { capture: true });
        });
        // Let the browser respond to the visitor first.
        setTimeout(function () {
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', run);
            } else {
                run();
            }
        }, 50);
    }

    function run() {
        var restore = replayPageEvents();
        var pending = 1;
        function done() {
            if (--pending === 0) {
                restore();
            }
        }
        var queue = Array.prototype.slice.call(document.querySelectorAll('script[type="edu/delayed"]'));
        (function next() {
            var old = queue.shift();
            if (old) {
                pending++;
                execute(old, next, done);
            } else {
                done();
            }
        })();
    }

    function execute(old, next, done) {
        var script = document.createElement('script');
        Array.prototype.forEach.call(old.attributes, function (attribute) {
            if (attribute.name !== 'type' && attribute.name !== 'data-edu-type') {
                script.setAttribute(attribute.name, attribute.value);
            }
        });
        if (old.dataset.eduType) {
            script.type = old.dataset.eduType;
        }
        if (old.src) {
            // An independent (async) script doesn't hold up the ones after it.
            var independent = old.async;
            script.async = independent;
            script.onload = script.onerror = function () {
                done();
                if (!independent) {
                    next();
                }
            };
            old.replaceWith(script);
            if (independent) {
                next();
            }
        } else {
            script.textContent = old.textContent;
            old.replaceWith(script);
            done();
            next();
        }
    }

    /* "DOMContentLoaded" and "load" are over by now: call such listeners right away. */
    function replayPageEvents() {
        var undo = [[window, 'load'], [window, 'DOMContentLoaded'], [document, 'DOMContentLoaded']].map(function (item) {
            var target = item[0], name = item[1], original = target.addEventListener;
            target.addEventListener = function (type, listener) {
                var over = name === 'load' ? document.readyState === 'complete' : document.readyState !== 'loading';
                if (type === name && over && listener) {
                    setTimeout(function () {
                        var event = new Event(name);
                        if (listener.handleEvent) {
                            listener.handleEvent(event);
                        } else {
                            listener.call(target, event);
                        }
                    });
                } else {
                    original.apply(target, arguments);
                }
            };
            return function () { target.addEventListener = original; };
        });
        return function () { undo.reverse().forEach(function (fn) { fn(); }); };
    }
})();
