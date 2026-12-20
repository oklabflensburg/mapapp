#!/usr/bin/env bash
# Interactive menu for the Makefile dev commands.
# Usage: ./menu.sh
set -euo pipefail
cd "$(dirname "$0")"

targets=(
  "frontend|Start the Vite development server"
  "frontend-build|Type-check and build the frontend"
  "backend|Start the backend and database containers"
  "backend-all|Start all containers incl. routing (GraphHopper)"
  "backend-down|Stop the backend containers"
  "backend-logs|Follow backend container logs"
  "translations|Sync translation catalogs"
)

while true; do
  printf '\n=== AccessApp dev menu ===\n'
  for i in "${!targets[@]}"; do
    IFS='|' read -r target description <<< "${targets[$i]}"
    printf '  %d) %-16s %s\n' "$((i + 1))" "$target" "$description"
  done
  printf '  q) quit\n\n'

  read -rp "Select a command: " choice || break
  if [[ "$choice" == "q" || "$choice" == "Q" ]]; then
    break
  fi

  if [[ ! "$choice" =~ ^[0-9]+$ ]] || (( choice < 1 || choice > ${#targets[@]} )); then
    printf 'Invalid selection: %s\n' "$choice"
    continue
  fi

  IFS='|' read -r target _ <<< "${targets[$((choice - 1))]}"
  printf '\n--> make %s\n\n' "$target"
  make "$target" || printf '\n(!) make %s exited with an error\n' "$target"
  printf '\n'
  read -rp "Press Enter to return to the menu (Ctrl-C to exit)..." || break
done

printf 'Bye!\n'
