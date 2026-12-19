import { useEffect, useRef, useState } from 'react';
import { Calendar as CalendarIcon, ChevronLeft, ChevronRight } from 'lucide-react';

interface DatePickerFieldProps {
  id?: string;
  label: string;
  value: string; // YYYY-MM-DD or ''
  onChange: (isoDate: string) => void;
  required?: boolean;
  placeholder?: string;
}

export function DatePickerField({
  id,
  label,
  value,
  onChange,
  required = false,
  placeholder = 'yyyy/mm/dd',
}: DatePickerFieldProps) {
  const [text, setText] = useState(value ? value.replace(/-/g, '/') : '');
  const [open, setOpen] = useState(false);
  const [calYear, setCalYear] = useState(() => {
    const y = Number(value?.slice(0, 4));
    return y || new Date().getFullYear();
  });
  const [calMonth, setCalMonth] = useState(() => {
    const m = Number(value?.slice(5, 7));
    return m || new Date().getMonth() + 1;
  });
  const wrapRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    setText(value ? value.replace(/-/g, '/') : '');
    if (value && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
      setCalYear(Number(value.slice(0, 4)));
      setCalMonth(Number(value.slice(5, 7)));
    }
  }, [value]);

  useEffect(() => {
    if (!open) return;
    const onDocClick = (e: MouseEvent) => {
      if (wrapRef.current && !wrapRef.current.contains(e.target as Node)) {
        setOpen(false);
      }
    };
    document.addEventListener('mousedown', onDocClick);
    return () => document.removeEventListener('mousedown', onDocClick);
  }, [open]);

  const handleTextChange = (raw: string) => {
    setText(raw);
    const cleaned = raw.trim().replace(/\//g, '-');
    if (!cleaned) {
      onChange('');
      return;
    }
    if (/^\d{4}-\d{2}-\d{2}$/.test(cleaned)) {
      onChange(cleaned);
    }
  };

  const firstDow = new Date(calYear, calMonth - 1, 1).getDay();
  const daysInMonth = new Date(calYear, calMonth, 0).getDate();
  const weeks: (number | null)[][] = [];
  let row: (number | null)[] = Array(firstDow).fill(null);
  for (let d = 1; d <= daysInMonth; d++) {
    row.push(d);
    if (row.length === 7) {
      weeks.push(row);
      row = [];
    }
  }
  if (row.length > 0) {
    while (row.length < 7) row.push(null);
    weeks.push(row);
  }

  const shiftMonth = (delta: number) => {
    const dt = new Date(calYear, calMonth - 1 + delta, 1);
    setCalYear(dt.getFullYear());
    setCalMonth(dt.getMonth() + 1);
  };

  const selectDay = (d: number) => {
    const iso = `${calYear}-${String(calMonth).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
    onChange(iso);
    setText(iso.replace(/-/g, '/'));
    setOpen(false);
  };

  return (
    <div ref={wrapRef} className="relative">
      <label
        htmlFor={id}
        className="block text-xs font-medium text-[#6b6b6b] dark:text-[#8b8e95] mb-1.5"
      >
        {label}
      </label>
      <div className="flex items-center gap-2 border-b border-[#d6d3cc] dark:border-[#32363f] focus-within:border-[#171717] dark:focus-within:border-[#ededef] transition-colors">
        <input
          id={id}
          type="text"
          value={text}
          required={required}
          maxLength={10}
          placeholder={placeholder}
          autoComplete="off"
          onChange={(e) => handleTextChange(e.target.value)}
          className="w-full bg-transparent py-2 text-sm font-mono tabular-nums text-[#171717] dark:text-[#ededef] placeholder:text-[#9ca3af] dark:placeholder:text-[#525866] focus:outline-none"
        />
        <button
          type="button"
          onClick={() => setOpen((o) => !o)}
          aria-label="カレンダーから日付を選択"
          className="p-1.5 border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] text-[#525252] dark:text-[#a1a1aa] transition-colors shrink-0 cursor-pointer mb-1"
        >
          <CalendarIcon className="w-3.5 h-3.5" strokeWidth={1.6} />
        </button>
      </div>

      {open && (
        <div className="absolute left-0 top-full mt-2 z-50 w-64 bg-[#faf9f7] dark:bg-[#16181c] shadow-xl p-3 border-t border-b border-[#d6d3cc] dark:border-[#32363f]">
          <div className="flex items-center justify-between mb-2 pb-2 border-b border-[#e2dfd9] dark:border-[#262930]">
            <button
              type="button"
              onClick={() => shiftMonth(-1)}
              aria-label="前の月"
              className="p-1 border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
            >
              <ChevronLeft className="w-3.5 h-3.5" />
            </button>
            <span className="text-xs font-semibold font-mono tabular-nums">
              {calYear}年 {calMonth}月
            </span>
            <button
              type="button"
              onClick={() => shiftMonth(1)}
              aria-label="次の月"
              className="p-1 border border-[#d6d3cc] dark:border-[#32363f] hover:border-[#171717] dark:hover:border-[#ededef] cursor-pointer"
            >
              <ChevronRight className="w-3.5 h-3.5" />
            </button>
          </div>
          <table className="w-full border-collapse text-center text-xs font-mono tabular-nums">
            <thead>
              <tr className="text-[#6b6b6b] dark:text-[#8b8e95]">
                <th className="py-1 font-normal text-[#991b1b] dark:text-[#c76d6d]">日</th>
                <th className="py-1 font-normal">月</th>
                <th className="py-1 font-normal">火</th>
                <th className="py-1 font-normal">水</th>
                <th className="py-1 font-normal">木</th>
                <th className="py-1 font-normal">金</th>
                <th className="py-1 font-normal text-[#3b4d6b] dark:text-[#8da2c4]">土</th>
              </tr>
            </thead>
            <tbody>
              {weeks.map((week, wi) => (
                <tr key={wi}>
                  {week.map((day, di) => {
                    if (!day) return <td key={di} className="p-0.5" />;
                    const iso = `${calYear}-${String(calMonth).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
                    const isSelected = iso === value;
                    return (
                      <td key={di} className="p-0.5">
                        <button
                          type="button"
                          onClick={() => selectDay(day)}
                          className={`w-full py-1 text-xs border transition-colors cursor-pointer ${
                            isSelected
                              ? 'border-[#171717] dark:border-[#ededef] bg-[#171717] text-[#faf9f7] dark:bg-[#ededef] dark:text-[#111214] font-semibold'
                              : 'border-transparent hover:border-[#d6d3cc] dark:hover:border-[#32363f]'
                          }`}
                        >
                          {day}
                        </button>
                      </td>
                    );
                  })}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
