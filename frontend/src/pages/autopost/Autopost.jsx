import { useCallback, useEffect, useState } from 'react';
import { RefreshCw, CheckCircle2, AlertCircle, Clock, Repeat2, ExternalLink, Film, MinusCircle } from 'lucide-react';
import crosspostService from '../../services/crosspost';
import statsService from '../../services/stats';
import { useToast } from '../../context/ToastContext';
import { useRefetchOnVisible } from '../../hooks/useRefetchOnVisible';
import { SocialIcons } from '../../components/social/SocialSection';
import PageHeader from '../../components/ui/PageHeader';
import Button from '../../components/ui/Button';
import Switch from '../../components/ui/Switch';
import EmptyState from '../../components/ui/EmptyState';
import LoadError from '../../components/ui/LoadError';
import { CardSkeleton } from '../../components/ui/Skeleton';

// where SocialCallback goes back to after logging in on the platform
const OAUTH_RETURN_KEY = 'gonia.oauth.return';

const ACCOUNTS = [
    { id: 'instagram', label: 'Instagram', role: 'stąd biorę rolki', color: 'bg-gradient-to-tr from-yellow-400 via-red-500 to-purple-500' },
    { id: 'youtube', label: 'YouTube', role: 'Shorts', color: 'bg-red-600' },
    { id: 'tiktok', label: 'TikTok', role: 'film', color: 'bg-black' },
];
const TARGETS = ACCOUNTS.filter((a) => a.id !== 'instagram');

function ago(ts) {
    if (!ts) return null;
    const d = new Date(ts.replace(' ', 'T'));
    if (Number.isNaN(d.getTime())) return null;
    const min = Math.max(0, Math.round((Date.now() - d.getTime()) / 60000));
    if (min < 1) return 'przed chwilą';
    if (min < 60) return `${min} min temu`;
    if (min < 24 * 60) return `${Math.round(min / 60)} godz. temu`;
    return d.toLocaleDateString('pl-PL', { day: 'numeric', month: 'short' });
}

/**
 * Automat: one switch, the three accounts it needs, and the latest reels with
 * a green / yellow / red mark per platform. Nothing to do here when all is green.
 */
export default function Autopost() {
    const toast = useToast();
    const [data, setData] = useState(null);
    const [failed, setFailed] = useState(false);
    const [running, setRunning] = useState(false);

    const load = useCallback(async () => {
        try {
            const res = await crosspostService.get();
            if (res?.success) {
                setData(res.data);
                setFailed(false);
            } else setFailed(true);
        } catch {
            setFailed(true);
        }
    }, []);

    useEffect(() => {
        load();
    }, [load]);
    useRefetchOnVisible(load);

    const connect = async (platform) => {
        try {
            const res = await statsService.getSocialAuthUrl(platform);
            if (res?.success && res.data?.url) {
                sessionStorage.setItem(OAUTH_RETURN_KEY, '/autopost');
                window.location.href = res.data.url;
                return;
            }
            toast.error(res?.message || 'Brak kluczy na serwerze');
        } catch (err) {
            toast.error(err?.message || 'Brak kluczy na serwerze');
        }
    };

    const save = async (patch, undoable = false) => {
        const before = data.settings;
        setData((d) => ({ ...d, settings: { ...d.settings, ...patch } }));
        try {
            const res = await crosspostService.save(patch);
            if (!res?.success) throw new Error(res?.message);
            setData(res.data);
            if (undoable) {
                const undo = Object.fromEntries(Object.keys(patch).map((k) => [k, before[k]]));
                toast.success(patch.enabled ? 'Automat włączony' : 'Automat wyłączony', { action: { label: 'Cofnij', onClick: () => save(undo) } });
            }
        } catch (err) {
            setData((d) => ({ ...d, settings: before }));
            toast.error(err?.message || 'Nie udało się zapisać');
        }
    };

    const run = async () => {
        setRunning(true);
        try {
            const res = await crosspostService.run();
            if (!res?.success) throw new Error(res?.message);
            setData((d) => ({ ...d, settings: res.data.settings, items: res.data.items }));
            if (res.data.busy) toast.info('Automat właśnie wysyła. Zajrzyj za chwilę.');
            else if (res.data.error) toast.error(res.data.error, { duration: 7000 });
            else if (res.data.sent?.length) toast.success('Wysłano. Sprawdź listę poniżej.');
            else toast.info('Brak nowych rolek');
        } catch (err) {
            toast.error(err?.message || 'Nie udało się sprawdzić');
        } finally {
            setRunning(false);
        }
    };

    const retry = async (item, target) => {
        try {
            const res = await crosspostService.retry(item.id, target);
            if (!res?.success) throw new Error(res?.message);
            setData((d) => ({ ...d, items: res.data.items }));
            toast.success('W kolejce. Pójdzie przy najbliższym sprawdzeniu.', { action: { label: 'Wyślij teraz', onClick: run } });
        } catch (err) {
            toast.error(err?.message || 'Nie udało się');
        }
    };

    if (failed && !data) return <LoadError message="Nie udało się wczytać automatu" onRetry={load} />;
    if (!data) {
        return (
            <div className="space-y-3">
                <CardSkeleton className="h-24" />
                <CardSkeleton className="h-40" />
            </div>
        );
    }

    const { settings, accounts, items } = data;
    const sourceReady = accounts.instagram.ready;
    const anyTarget = TARGETS.some((t) => settings[t.id] && accounts[t.id].ready);
    const canRun = sourceReady && anyTarget;
    const missing = ACCOUNTS.filter((a) => !accounts[a.id].ready && (a.id === 'instagram' || settings[a.id]));

    let statusText;
    let statusTone;
    if (!settings.enabled) {
        statusText = canRun ? 'Wyłączony' : 'Najpierw połącz konta poniżej';
        statusTone = 'text-ink-muted';
    } else if (settings.last_error) {
        statusText = settings.last_error;
        statusTone = 'text-red-600';
    } else if (missing.length) {
        statusText = `Brakuje: ${missing.map((a) => a.label).join(', ')}`;
        statusTone = 'text-amber-600';
    } else {
        statusText = settings.last_check_at ? `Działa · sprawdzono ${ago(settings.last_check_at)}` : 'Działa · pierwsze sprawdzenie w ciągu 15 min';
        statusTone = 'text-emerald-600';
    }

    return (
        <div className="space-y-5 animate-fade-in">
            <PageHeader title="Automat" subtitle="Nowa rolka z Instagrama sama idzie na YouTube i TikToka" />

            <div className="card card-pad">
                <button
                    type="button"
                    role="switch"
                    aria-checked={settings.enabled}
                    disabled={!settings.enabled && !canRun}
                    onClick={() => save({ enabled: !settings.enabled }, true)}
                    className="w-full flex items-center gap-3 text-left disabled:opacity-60"
                >
                    <div className="flex-1 min-w-0">
                        <div className="text-base font-bold text-ink">Automat</div>
                        <div className={`text-sm font-semibold mt-0.5 ${statusTone}`}>{statusText}</div>
                    </div>
                    <Switch on={settings.enabled} />
                </button>
                {settings.enabled && canRun && (
                    <Button variant="soft" size="sm" icon={RefreshCw} loading={running} onClick={run} className="mt-3">
                        Sprawdź teraz
                    </Button>
                )}
            </div>

            <section>
                <h2 className="text-xs font-bold uppercase tracking-wider text-ink-muted mb-2 px-1">Konta</h2>
                <div className="card divide-y divide-line">
                    {ACCOUNTS.map((a) => (
                        <AccountRow
                            key={a.id}
                            account={a}
                            state={accounts[a.id]}
                            on={a.id === 'instagram' ? true : settings[a.id]}
                            onToggle={a.id === 'instagram' ? null : () => save({ [a.id]: !settings[a.id] })}
                            onConnect={() => connect(a.id)}
                        />
                    ))}
                </div>
            </section>

            <section>
                <h2 className="text-xs font-bold uppercase tracking-wider text-ink-muted mb-2 px-1">Ostatnie rolki</h2>
                {items.length === 0 ? (
                    <div className="card">
                        <EmptyState
                            compact
                            icon={Film}
                            title="Jeszcze nic"
                            text={settings.enabled ? 'Pojawi się tu pierwsza rolka opublikowana po włączeniu automatu.' : 'Włącz automat — starsze rolki nie będą wysyłane.'}
                        />
                    </div>
                ) : (
                    <div className="space-y-2">
                        {items.map((item) => (
                            <ItemRow key={item.id} item={item} onRetry={retry} />
                        ))}
                    </div>
                )}
            </section>
        </div>
    );
}

function AccountRow({ account, state, on, onToggle, onConnect }) {
    let text;
    let tone = 'text-ink-muted';
    if (!state.configured) text = 'Brak kluczy na serwerze';
    else if (state.ready) {
        text = account.id === 'tiktok' && state.mode === 'draft' ? 'Połączono · trafia do szkiców' : 'Połączono';
        tone = 'text-emerald-600';
    } else if (state.connected) {
        text = 'Połącz ponownie, żeby pozwolić na wysyłanie';
        tone = 'text-amber-600';
    } else {
        text = 'Niepołączone';
        tone = 'text-amber-600';
    }

    return (
        <div className={`flex items-center gap-3 px-4 py-3 ${on ? '' : 'opacity-60'}`}>
            <span className={`w-9 h-9 rounded-xl ${account.color} text-white flex items-center justify-center shrink-0`}>{SocialIcons[account.id]}</span>
            <div className="flex-1 min-w-0">
                <div className="text-sm font-bold text-ink">
                    {account.label} <span className="font-normal text-ink-muted">· {account.role}</span>
                </div>
                <div className={`text-xs font-semibold truncate ${tone}`}>{text}</div>
            </div>
            {state.configured && !state.ready && on && (
                <Button variant="primary" size="sm" onClick={onConnect}>
                    Połącz
                </Button>
            )}
            {state.ready && onToggle && (
                <button type="button" role="switch" aria-checked={on} aria-label={`Wysyłaj na ${account.label}`} onClick={onToggle} className="shrink-0">
                    <Switch on={on} />
                </button>
            )}
            {state.ready && !onToggle && <CheckCircle2 size={20} className="text-emerald-500 shrink-0" />}
        </div>
    );
}

const STATUS = {
    done: { icon: CheckCircle2, cls: 'bg-emerald-50 text-emerald-700', label: 'wysłano' },
    pending: { icon: Clock, cls: 'bg-amber-50 text-amber-700', label: 'w kolejce' },
    failed: { icon: AlertCircle, cls: 'bg-red-50 text-red-700', label: 'błąd' },
    off: { icon: MinusCircle, cls: 'bg-slate-100 text-slate-500', label: 'pominięto' },
};

function ItemRow({ item, onRetry }) {
    // one line of explanation at most: the first problem (or "private until the audit")
    const note = TARGETS.map((t) => (item[t.id].note ? `${t.label}: ${item[t.id].note}` : null)).filter(Boolean)[0];

    return (
        <div className="card p-3">
            <div className="flex items-center gap-3">
                {item.thumbnail_url ? (
                    <img src={item.thumbnail_url} alt="" loading="lazy" referrerPolicy="no-referrer" className="w-12 h-16 rounded-lg object-cover bg-line shrink-0" />
                ) : (
                    <span className="w-12 h-16 rounded-lg bg-line flex items-center justify-center text-ink-muted shrink-0">
                        <Film size={18} />
                    </span>
                )}
                <div className="flex-1 min-w-0">
                    <div className="text-sm font-semibold text-ink truncate">{item.caption || 'Rolka bez opisu'}</div>
                    <div className="text-xs text-ink-muted">{ago(item.posted_at)}</div>
                    <div className="flex flex-wrap items-center gap-1.5 mt-1.5">
                        {TARGETS.map((t) => (
                            <StatusChip key={t.id} target={t} state={item[t.id]} onRetry={() => onRetry(item, t.id)} />
                        ))}
                    </div>
                </div>
                {item.permalink && (
                    <a href={item.permalink} target="_blank" rel="noreferrer" className="shrink-0 w-11 h-11 flex items-center justify-center text-ink-muted hover:text-ink" aria-label="Otwórz na Instagramie">
                        <ExternalLink size={16} />
                    </a>
                )}
            </div>
            {note && <p className="text-xs text-ink-soft mt-2 leading-snug">{note}</p>}
        </div>
    );
}

function StatusChip({ target, state, onRetry }) {
    const s = STATUS[state.status] || STATUS.off;
    const Icon = s.icon;
    const body = (
        <>
            <Icon size={12} strokeWidth={2.5} />
            {target.label}: {s.label}
        </>
    );
    const cls = `inline-flex items-center gap-1 rounded-full px-2 py-1 text-[11px] font-bold ${s.cls}`;

    if (state.status === 'done' && state.url) {
        return (
            <a href={state.url} target="_blank" rel="noreferrer" className={cls}>
                {body}
            </a>
        );
    }
    if (state.status === 'failed' || state.status === 'off') {
        return (
            <button type="button" onClick={onRetry} className={`${cls} hover:opacity-80`} title="Wyślij ponownie">
                {body}
                <Repeat2 size={12} strokeWidth={2.5} className="ml-0.5" />
                {state.status === 'failed' ? 'ponów' : 'wyślij'}
            </button>
        );
    }
    return <span className={cls}>{body}</span>;
}
