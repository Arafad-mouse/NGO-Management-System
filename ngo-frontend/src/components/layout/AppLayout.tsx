import React, { useEffect, useState } from "react";
import { Outlet } from "react-router-dom";
import { AppSidebar } from "./Sidebar";
import { Topbar } from "./Topbar";
import { GlobalSearch } from "./GlobalSearch";
import { ToastContainer } from "@/components/ui/toast-system";
import { SidebarProvider, SidebarInset } from "@/components/ui/sidebar";
import { useAuthStore, useBranchStore } from "@/store";

export const AppLayout: React.FC = () => {
  const [isSearchOpen, setIsSearchOpen] = useState(false);

  // Branch store resets to demo seed data on reload; refetch live branches once mounted.
  useEffect(() => {
    if (useAuthStore.getState().isLive) void useBranchStore.getState().fetchBranches();
  }, []);

  return (
    <SidebarProvider>
      <AppSidebar />
      <SidebarInset>
        <Topbar onOpenSearch={() => setIsSearchOpen(true)} />
        <main className="flex-1 overflow-y-auto p-4 sm:p-6 lg:p-8">
          <div className="mx-auto max-w-7xl">
            <Outlet />
          </div>
        </main>
      </SidebarInset>

      {/* Modals */}
      <GlobalSearch
        isOpen={isSearchOpen}
        onClose={() => setIsSearchOpen(false)}
      />

      {/* Global Toast Alerts */}
      <ToastContainer />
    </SidebarProvider>
  );
};
