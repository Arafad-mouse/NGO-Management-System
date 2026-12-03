import React from "react";
import { cn } from "@/lib/cn";

interface StatCardProps {
  title: string;
  value: string | number;
  subtitle?: string;
  trend?: {
    value: string;
  };
  className?: string;
  onClick?: () => void;
}

export const StatCard: React.FC<StatCardProps> = ({
  title,
  value,
  subtitle,
  trend,
  className,
  onClick,
}) => {
  return (
    <div
      onClick={onClick}
      className={cn(
        "flex min-h-[124px] min-w-0 flex-1 basis-[274px] flex-col justify-between rounded-xl bg-[#F7F8F6] p-6 transition-colors dark:bg-slate-800/60",
        onClick && "cursor-pointer hover:bg-[#eff0ea] dark:hover:bg-slate-800",
        className
      )}
    >
      <div className="min-w-0">
        <span className="block text-[13px] leading-[18px] text-[#7A7A7A] dark:text-slate-400">
          {title}
        </span>
        {trend && (
          <div className="mt-1 flex items-center gap-1 text-xs leading-4">
            <span className="rounded-full bg-accent-300 px-2 text-black">
              {trend.value}
            </span>
            <span className="text-[#7A7A7A] dark:text-slate-400">
              vs last week
            </span>
          </div>
        )}
      </div>
      <div className="flex items-baseline gap-1.5">
        <span className="shrink-0 text-3xl leading-9 financial-value text-black dark:text-white">
          {value}
        </span>
        {subtitle && (
          <span
            title={subtitle}
            className="min-w-0 flex-1 truncate text-right text-xs leading-4 text-[#7A7A7A] dark:text-slate-400"
          >
            {subtitle}
          </span>
        )}
      </div>
    </div>
  );
};
