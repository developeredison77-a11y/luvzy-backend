import { useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { CalendarDays, ChevronDown, ChevronLeft, ChevronRight, X } from 'lucide-react';

type Props = {
    ariaLabel: string;
    value: string;
    onChange: (value: string) => void;
    min?: string;
    max?: string;
    invalid?: boolean;
};

const weekdays = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];
const parseDate = (value: string) => {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value);
    return match ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3])) : null;
};
const toDateKey = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
const formatDate = (date: Date) => new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }).format(date);
const formatMonth = (date: Date) => new Intl.DateTimeFormat('en-IN', { month: 'long', year: 'numeric' }).format(date);
const formatMonthName = (date: Date) => new Intl.DateTimeFormat('en-IN', { month: 'long' }).format(date);

export default function AdminDatePicker({ ariaLabel, value, onChange, min, max, invalid = false }: Props) {
    const fieldRef = useRef<HTMLButtonElement>(null);
    const dialogRef = useRef<HTMLDialogElement>(null);
    const dialogId = useId();
    const selectedDate = parseDate(value);
    const today = new Date();
    const todayKey = toDateKey(today);
    const [open, setOpen] = useState(false);
    const [selectingYear, setSelectingYear] = useState(false);
    const [viewMonth, setViewMonth] = useState(() => {
        const initial = parseDate(value) ?? new Date();
        return new Date(initial.getFullYear(), initial.getMonth(), 1);
    });
    const decadeStart = Math.floor(viewMonth.getFullYear() / 10) * 10;
    const years = Array.from({ length: 10 }, (_, index) => decadeStart + index);
    useEffect(() => {
        if (open && dialogRef.current && !dialogRef.current.open) dialogRef.current.showModal();
    }, [open]);

    const calendarStart = new Date(viewMonth.getFullYear(), viewMonth.getMonth(), 1 - new Date(viewMonth.getFullYear(), viewMonth.getMonth(), 1).getDay());
    const days = Array.from({ length: 42 }, (_, index) => {
        const date = new Date(calendarStart.getFullYear(), calendarStart.getMonth(), calendarStart.getDate() + index);
        const key = toDateKey(date);
        return { date, key, inMonth: date.getMonth() === viewMonth.getMonth(), disabled: Boolean((min && key < min) || (max && key > max)) };
    });
    const todayDisabled = Boolean((min && todayKey < min) || (max && todayKey > max));
    const changeMonth = (offset: number) => setViewMonth((current) => new Date(current.getFullYear(), current.getMonth() + offset, 1));
    const closeCalendar = () => dialogRef.current?.close();
    const chooseDate = (key: string) => {
        onChange(key);
        const date = parseDate(key);
        if (date) setViewMonth(new Date(date.getFullYear(), date.getMonth(), 1));
        closeCalendar();
    };
    const toggleCalendar = () => {
        if (open) {
            closeCalendar();
            return;
        }
        if (!open) {
            const date = selectedDate ?? new Date();
            setViewMonth(new Date(date.getFullYear(), date.getMonth(), 1));
            setSelectingYear(false);
        }
        setOpen(true);
    };

    return <>
        <button
            ref={fieldRef}
            type="button"
            aria-label={selectedDate ? `${ariaLabel}: ${formatDate(selectedDate)}` : ariaLabel}
            aria-invalid={invalid || undefined}
            aria-haspopup="dialog"
            aria-expanded={open}
            aria-controls={dialogId}
            onClick={toggleCalendar}
            className="flex h-11 w-full min-w-0 items-center justify-between gap-3 rounded-xl border border-[#e9e5f5] bg-white px-3 text-left text-[13px] font-medium text-[#3b3156] shadow-[0_1px_2px_rgba(36,19,75,.04)] transition hover:border-[#d6caff] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-300"
        >
            <span className={value ? 'truncate' : 'truncate text-slate-400'}>{selectedDate ? formatDate(selectedDate) : 'Select date'}</span>
            <CalendarDays aria-hidden="true" className="size-4 shrink-0 text-violet-600" />
        </button>
        {open && typeof document !== 'undefined' && createPortal(
            <dialog
                ref={dialogRef}
                id={dialogId}
                aria-label={`Select ${ariaLabel.toLowerCase()}`}
                className="admin-dialog admin-dialog--calendar"
                onClose={() => { setOpen(false); fieldRef.current?.focus(); }}
                onClick={(event) => { if (event.target === event.currentTarget) closeCalendar(); }}
            >
                <div className="admin-dialog__content">
                    <div className="flex items-center justify-between gap-2">
                        {selectingYear ? <>
                            <div>
                                <p className="text-[11px] font-medium text-slate-400">Choose a year</p>
                                <h2 className="text-sm font-semibold text-[#24134b]">{decadeStart}–{decadeStart + 9}</h2>
                            </div>
                            <div className="flex items-center gap-1">
                                <button type="button" aria-label="Previous decade" onClick={() => setViewMonth((current) => new Date(current.getFullYear() - 10, current.getMonth(), 1))} className="grid size-9 place-items-center rounded-lg text-slate-500 hover:bg-violet-50 hover:text-violet-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-400"><ChevronLeft aria-hidden="true" className="size-4" /></button>
                                <button type="button" aria-label="Next decade" onClick={() => setViewMonth((current) => new Date(current.getFullYear() + 10, current.getMonth(), 1))} className="grid size-9 place-items-center rounded-lg text-slate-500 hover:bg-violet-50 hover:text-violet-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-400"><ChevronRight aria-hidden="true" className="size-4" /></button>
                                <button type="button" aria-label="Close calendar" onClick={closeCalendar} className="grid size-9 place-items-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-400"><X aria-hidden="true" className="size-4" /></button>
                            </div>
                        </> : <>
                            <div className="flex items-center gap-1">
                                <h2 className="text-sm font-semibold text-[#24134b]">{formatMonthName(viewMonth)}</h2>
                                <button type="button" aria-label={`Choose year, currently ${viewMonth.getFullYear()}`} onClick={() => setSelectingYear(true)} className="inline-flex items-center gap-1 rounded-md px-1.5 py-1 text-sm font-semibold text-violet-700 transition hover:bg-violet-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-400">
                                    {viewMonth.getFullYear()}<ChevronDown aria-hidden="true" className="size-3.5" />
                                </button>
                            </div>
                            <div className="flex items-center gap-1">
                                <button type="button" aria-label="Previous month" onClick={() => changeMonth(-1)} className="grid size-9 place-items-center rounded-lg text-slate-500 hover:bg-violet-50 hover:text-violet-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-400"><ChevronLeft aria-hidden="true" className="size-4" /></button>
                                <button type="button" aria-label="Next month" onClick={() => changeMonth(1)} className="grid size-9 place-items-center rounded-lg text-slate-500 hover:bg-violet-50 hover:text-violet-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-400"><ChevronRight aria-hidden="true" className="size-4" /></button>
                                <button type="button" aria-label="Close calendar" onClick={closeCalendar} className="grid size-9 place-items-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-400"><X aria-hidden="true" className="size-4" /></button>
                            </div>
                        </>}
                    </div>
                    {selectingYear ? <div role="group" aria-label={`Years ${decadeStart} to ${decadeStart + 9}`} className="mt-4 grid grid-cols-2 gap-2">
                        {years.map((year) => <button key={year} type="button" aria-pressed={year === viewMonth.getFullYear()} onClick={() => { setViewMonth((current) => new Date(year, current.getMonth(), 1)); setSelectingYear(false); }} className={`h-10 rounded-lg text-sm font-medium tabular-nums transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-violet-400 ${year === viewMonth.getFullYear() ? 'bg-violet-600 text-white shadow-sm' : 'text-slate-700 hover:bg-violet-50 hover:text-violet-800'}`}>{year}</button>)}
                    </div> : <>
                    <div className="mt-3 grid grid-cols-7 text-center text-[11px] font-semibold text-slate-400" aria-hidden="true">
                        {weekdays.map((day) => <span key={day} className="py-2">{day}</span>)}
                    </div>
                    <div role="grid" aria-label={formatMonth(viewMonth)} className="grid grid-cols-7 gap-y-1">
                        {days.map(({ date, key, inMonth, disabled }) => <div role="gridcell" key={key} className="grid place-items-center">
                            <button
                                type="button"
                                aria-label={formatDate(date)}
                                aria-pressed={key === value}
                                disabled={disabled}
                                onClick={() => chooseDate(key)}
                                className={`grid size-9 place-items-center rounded-lg text-[13px] tabular-nums transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-violet-400 ${key === value ? 'bg-violet-600 font-semibold text-white shadow-sm' : key === todayKey ? 'font-semibold text-violet-700 hover:bg-violet-50' : inMonth ? 'text-slate-700 hover:bg-violet-50 hover:text-violet-800' : 'text-slate-300 hover:bg-slate-50'} disabled:cursor-not-allowed disabled:opacity-35`}
                            >{date.getDate()}</button>
                        </div>)}
                    </div>
                    </>}
                    {!selectingYear && <div className="mt-3 flex items-center justify-between border-t border-slate-100 pt-3">
                        <button type="button" disabled={!value} onClick={() => chooseDate('')} className="rounded-lg px-2 py-1.5 text-xs font-semibold text-slate-500 hover:bg-slate-50 hover:text-violet-700 disabled:cursor-not-allowed disabled:opacity-40">Clear</button>
                        <button type="button" disabled={todayDisabled} onClick={() => chooseDate(todayKey)} className="rounded-lg px-2 py-1.5 text-xs font-semibold text-violet-700 hover:bg-violet-50 disabled:cursor-not-allowed disabled:opacity-40">Today</button>
                    </div>}
                </div>
            </dialog>,
            document.body,
        )}
    </>;
}
