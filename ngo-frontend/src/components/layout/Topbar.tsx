import React, { useState, useEffect } from "react";
import {
  useAuthStore,
  useBranchStore,
  useNotificationStore,
  useOrgStore,
} from "@/store";
import { useNavigate, useLocation } from "react-router-dom";
import {
  Search,
  Bell,
  Sun,
  Moon,
  Building,
  ChevronDown,
} from "@/lib/icons";
import { SidebarTrigger } from "@/components/ui/sidebar";
import { NotificationCenter } from "./NotificationCenter";

interface TopbarProps {
  onOpenSearch: () => void;
}

export const Topbar: React.FC<TopbarProps> = ({
  onOpenSearch,
}) => {
  const navigate = useNavigate();
  const location = useLocation();
  const { user } = useAuthStore();
  const { branches, selectedBranchId, setSelectedBranch } = useBranchStore();
  const unreadCount = useNotificationStore((s) => s.getUnreadCount());
  const org = useOrgStore((s) => s.settings);

  const [isNotifOpen, setIsNotifOpen] = useState(false);
  const [isBranchDropdownOpen, setIsBranchDropdownOpen] = useState(false);

  const lastSegment =
    location.pathname.split("/").filter(Boolean).pop() || "dashboard";
  const pageTitle = lastSegment
    .replace(/-/g, " ")
    .replace(/\b\w/g, (c) => c.toUpperCase());

  // Initialize theme from localStorage or document
  const [isDarkMode, setIsDarkMode] = useState(() => {
    return (
      localStorage.getItem("ngo_theme") === "dark" ||
      document.documentElement.classList.contains("dark")
    );
  });

  useEffect(() => {
    if (isDarkMode) {
      document.documentElement.classList.add("dark");
      localStorage.setItem("ngo_theme", "dark");
    } else {
      document.documentElement.classList.remove("dark");
      localStorage.setItem("ngo_theme", "light");
    }
  }, [isDarkMode]);

  const toggleDarkMode = () => {
    setIsDarkMode((prev) => !prev);
  };

  const selectedBranch = branches.find((b) => b.id === selectedBranchId);

  const iconBtn =
    "flex h-9 w-9 items-center justify-center rounded-lg text-[#6D6E75] hover:bg-white hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-100 transition-colors cursor-pointer";

  return (
    <header className="sticky top-0 z-20 w-full bg-white/95 px-3 sm:px-5 pt-3 pb-2 backdrop-blur-xs dark:bg-slate-900/95">
      <div className="flex items-center justify-between gap-3 rounded-xl bg-[#F7F8F6] px-4 py-3 dark:bg-slate-800/60">
        {/* Left: Sidebar toggle + Page title */}
        <div className="flex items-center gap-2 min-w-0">
          <SidebarTrigger />
          <h1 className="truncate text-[22px] font-bold leading-7 text-[#0C0D19] dark:text-white">
            {pageTitle}
          </h1>
        </div>

        {/* Right: Search + CTA + Branch + tools + notifications + user */}
        <div className="flex items-center gap-2 sm:gap-3">
          {/* Global Search trigger */}
          <button
            onClick={onOpenSearch}
            className="hidden sm:flex h-9 w-48 md:w-64 items-center gap-2 rounded-lg bg-white px-2.5 text-xs text-[#B1B2B5] hover:ring-1 hover:ring-slate-200 transition-all dark:bg-slate-900 dark:text-slate-400 cursor-pointer"
          >
            <Search className="h-3.5 w-3.5 text-[#6D6E75] shrink-0" />
            <span className="truncate flex-1 text-left">
              Search customer, loan, receipt
            </span>
            <kbd className="hidden md:inline-flex h-5 items-center rounded-md bg-[#F7F8F6] px-1.5 font-sans text-[10px] text-[#7A7A7A] dark:bg-slate-800">
              ⌘K
            </kbd>
          </button>
          <button
            onClick={onOpenSearch}
            className={`sm:hidden ${iconBtn}`}
            title="Search"
          >
            <Search className="h-4 w-4" />
          </button>

          {/* Branch Context Selector (Admin only) */}
          {user?.role === "admin" && (
            <div className="relative">
              <button
                onClick={() => setIsBranchDropdownOpen(!isBranchDropdownOpen)}
                className="flex items-center gap-1.5 rounded-lg bg-white px-2.5 sm:px-3 h-9 text-xs font-medium text-slate-700 hover:ring-1 hover:ring-slate-200 transition-all dark:bg-slate-900 dark:text-slate-200 cursor-pointer"
              >
                <Building className="h-3.5 w-3.5 text-brand-600 shrink-0" />
                <span className="hidden sm:inline">
                  {selectedBranch ? selectedBranch.name : "All Branches"}
                </span>
                <span className="sm:hidden">
                  {selectedBranch ? selectedBranch.name.split(" ")[0] : "All"}
                </span>
                <ChevronDown className="h-3 w-3 text-slate-400" />
              </button>

              {isBranchDropdownOpen && (
                <div className="absolute right-0 top-11 z-50 w-48 rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl dark:border-slate-800 dark:bg-slate-900 animate-in fade-in-0 zoom-in-95">
                  <div
                    onClick={() => {
                      setSelectedBranch(null);
                      setIsBranchDropdownOpen(false);
                    }}
                    className={`px-3 py-2 text-xs rounded-lg cursor-pointer transition-colors ${
                      selectedBranchId === null
                        ? "bg-brand-50 text-brand-800 font-semibold dark:bg-brand-950/40 dark:text-brand-300"
                        : "hover:bg-slate-100 dark:hover:bg-slate-800"
                    }`}
                  >
                    All Branches
                  </div>
                  {branches.map((b) => (
                    <div
                      key={b.id}
                      onClick={() => {
                        setSelectedBranch(b.id);
                        setIsBranchDropdownOpen(false);
                      }}
                      className={`px-3 py-2 text-xs rounded-lg cursor-pointer transition-colors ${
                        selectedBranchId === b.id
                          ? "bg-brand-50 text-brand-800 font-semibold dark:bg-brand-950/40 dark:text-brand-300"
                          : "hover:bg-slate-100 dark:hover:bg-slate-800"
                      }`}
                    >
                      {b.name}
                    </div>
                  ))}
                </div>
              )}
            </div>
          )}

          {/* Theme Toggle Button */}
          <button
            onClick={toggleDarkMode}
            className={iconBtn}
            title={isDarkMode ? "Switch to Light Mode" : "Switch to Dark Mode"}
            aria-label="Toggle theme"
          >
            {isDarkMode ? (
              <Sun className="h-[18px] w-[18px] text-amber-400 animate-in spin-in-180 duration-200" />
            ) : (
              <Moon className="h-[18px] w-[18px] animate-in spin-in-180 duration-200" />
            )}
          </button>

          {/* Notifications Icon + Center */}
          <div className="relative">
            <button
              onClick={() => setIsNotifOpen(!isNotifOpen)}
              className={`relative ${iconBtn}`}
              title="Notifications"
            >
              <Bell className="h-[18px] w-[18px]" />
              {unreadCount > 0 && (
                <span className="absolute top-1 right-1 h-2 w-2 rounded-full bg-[#F14848]" />
              )}
            </button>
            <NotificationCenter
              isOpen={isNotifOpen}
              onClose={() => setIsNotifOpen(false)}
            />
          </div>

          {/* User avatar → profile */}
          <button
            onClick={() => navigate(`/${user?.role || "admin"}/profile`)}
            className="flex items-center rounded-lg hover:ring-2 hover:ring-white dark:hover:ring-slate-700 transition-all cursor-pointer"
            title={`My Profile (${user?.name})`}
          >
            <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-accent-300 text-sm font-bold text-black">
              {user?.name?.substring(0, 2).toUpperCase() || "U"}
            </span>
          </button>
        </div>
      </div>
    </header>
  );
};
