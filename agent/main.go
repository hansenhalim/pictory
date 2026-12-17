// Command pictory-agent is the kiosk's local print service.
//
// The kiosk page renders each paper in the browser and posts the PNG here. The agent
// hands it to CUPS with `lp`, choosing the media from whether the frame is cut into
// strips, and putting single prints ahead of bulk ones in the queue.
//
// Endpoints:
//
//	GET  /health    reports whether the printer is known to CUPS, and how many sheets it has left
//	POST /print     multipart: paper (PNG), copies (1-20), cut (bool)
//	POST /poweroff  turns the kiosk machine off
//	POST /reboot    restarts the kiosk machine
//
// It listens on all interfaces (0.0.0.0:8001) by default, so other machines on the network
// can reach it; pass -addr 127.0.0.1:8001 to keep it on loopback. Any origin may print by
// default; pass -origins to accept only the listed ones, since any web page can send a form
// POST to the agent. The same goes for /poweroff and /reboot, which is accepted because the
// kiosk sits on the venue's private network.
//
// The agent runs unprivileged and powers off with `systemctl`, which asks logind; the
// installer (be/public/agent.sh) adds a polkit rule that lets the pictory-agent user do that.
//
// Build for the kiosk with:
//
//	GOOS=linux GOARCH=amd64 go build -o dist/pictory-agent .
package main

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"os"
	"os/exec"
	"regexp"
	"strconv"
	"strings"
	"time"
)

const (
	maxPaperBytes = 32 << 20
	maxCopies     = 20

	mediaUncut = "w288h432"
	mediaCut   = "w288h432-div2"
)

// runner executes a command and returns its combined output. It is swapped out in dry-run mode.
type runner func(ctx context.Context, name string, args ...string) ([]byte, error)

type server struct {
	printer string
	origins map[string]bool
	run     runner
	log     *slog.Logger
}

func main() {
	addr := flag.String("addr", env("PICTORY_AGENT_ADDR", "0.0.0.0:8001"), "address to listen on")
	printer := flag.String("printer", env("PICTORY_AGENT_PRINTER", "DS-RX1"), "CUPS printer name")
	origins := flag.String("origins", env("PICTORY_AGENT_ORIGINS", "*"), "comma-separated origins allowed to print, or * for any")
	dryRun := flag.Bool("dry-run", os.Getenv("PICTORY_AGENT_DRY_RUN") == "true", "log lp commands instead of running them")
	flag.Parse()

	logger := slog.New(slog.NewTextHandler(os.Stderr, nil))

	s := &server{
		printer: *printer,
		origins: parseOrigins(*origins),
		run:     execRunner,
		log:     logger,
	}

	if *dryRun {
		s.run = dryRunner(logger)
	}

	mux := http.NewServeMux()
	mux.HandleFunc("GET /health", s.health)
	mux.HandleFunc("POST /print", s.print)
	mux.HandleFunc("POST /poweroff", s.power("poweroff"))
	mux.HandleFunc("POST /reboot", s.power("reboot"))

	httpServer := &http.Server{
		Addr:              *addr,
		Handler:           s.cors(mux),
		ReadHeaderTimeout: 10 * time.Second,
	}

	logger.Info("listening", "addr", *addr, "printer", *printer, "origins", *origins, "dry_run", *dryRun)

	if err := httpServer.ListenAndServe(); err != nil {
		logger.Error("server stopped", "err", err)
		os.Exit(1)
	}
}

// cors lets the allowed origins call the agent, and rejects every other origin outright:
// a cross-origin form POST runs even when the browser hides the response.
func (s *server) cors(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		origin := r.Header.Get("Origin")

		if origin == "" {
			next.ServeHTTP(w, r)
			return
		}

		if !s.origins["*"] && !s.origins[origin] {
			writeError(w, http.StatusForbidden, "origin not allowed")
			return
		}

		header := w.Header()
		header.Set("Access-Control-Allow-Origin", origin)
		header.Add("Vary", "Origin")

		if r.Method == http.MethodOptions {
			header.Set("Access-Control-Allow-Methods", "GET, POST")
			header.Set("Access-Control-Allow-Headers", "Content-Type")
			header.Set("Access-Control-Max-Age", "600")

			if r.Header.Get("Access-Control-Request-Private-Network") == "true" {
				header.Set("Access-Control-Allow-Private-Network", "true")
			}

			w.WriteHeader(http.StatusNoContent)
			return
		}

		next.ServeHTTP(w, r)
	})
}

func (s *server) health(w http.ResponseWriter, r *http.Request) {
	output, err := s.run(r.Context(), "lpstat", "-p", s.printer)

	writeJSON(w, http.StatusOK, map[string]any{
		"printer":     s.printer,
		"ok":          err == nil,
		"status":      strings.TrimSpace(string(output)),
		"sheets_left": s.sheetsLeft(r.Context()),
	})
}

// Gutenprint's dye-sub backend reports the media left as a marker message, such as
// marker-message='28 native prints remaining on 6x4 (PC) media'. The marker level beside
// it is a percentage of the ribbon, not a count of prints.
var printsRemaining = regexp.MustCompile(`(?:^|\s)marker-message=['"]?(\d+) (?:native )?prints? remaining`)

// sheetsLeft reads the media count the printer's backend last reported to CUPS.
// CUPS only refreshes it when a job runs, so it lags until the next print.
// It is nil when unknown.
func (s *server) sheetsLeft(ctx context.Context) *int {
	output, err := s.run(ctx, "lpoptions", "-p", s.printer)
	if err != nil {
		return nil
	}

	return parseSheetsLeft(output)
}

func parseSheetsLeft(lpoptions []byte) *int {
	match := printsRemaining.FindSubmatch(lpoptions)
	if match == nil {
		return nil
	}

	count, err := strconv.Atoi(string(match[1]))
	if err != nil {
		return nil
	}

	return &count
}

func (s *server) print(w http.ResponseWriter, r *http.Request) {
	r.Body = http.MaxBytesReader(w, r.Body, maxPaperBytes)

	if err := r.ParseMultipartForm(maxPaperBytes); err != nil {
		writeError(w, http.StatusBadRequest, "invalid multipart form")
		return
	}
	defer r.MultipartForm.RemoveAll()

	copies, err := strconv.Atoi(r.FormValue("copies"))
	if err != nil || copies < 1 || copies > maxCopies {
		writeError(w, http.StatusUnprocessableEntity, fmt.Sprintf("copies must be between 1 and %d", maxCopies))
		return
	}

	cut := false
	if value := r.FormValue("cut"); value != "" {
		if cut, err = strconv.ParseBool(value); err != nil {
			writeError(w, http.StatusUnprocessableEntity, "cut must be a boolean")
			return
		}
	}

	paper, _, err := r.FormFile("paper")
	if err != nil {
		writeError(w, http.StatusUnprocessableEntity, "paper is required")
		return
	}
	defer paper.Close()

	path, err := savePNG(paper)
	if errors.Is(err, errNotPNG) {
		writeError(w, http.StatusUnprocessableEntity, "paper must be a PNG")
		return
	}
	if err != nil {
		s.log.Error("saving paper", "err", err)
		writeError(w, http.StatusInternalServerError, "could not save paper")
		return
	}
	defer os.Remove(path)

	output, err := s.run(r.Context(), "lp", lpArgs(s.printer, path, copies, cut)...)
	if err != nil {
		s.log.Error("printing", "err", err, "output", string(output))
		writeError(w, http.StatusBadGateway, strings.TrimSpace("lp failed: "+string(output)))
		return
	}

	s.log.Info("printed", "copies", copies, "cut", cut, "output", strings.TrimSpace(string(output)))

	writeJSON(w, http.StatusOK, map[string]any{
		"ok":     true,
		"output": strings.TrimSpace(string(output)),
	})
}

// power returns a handler that runs `systemctl <action>`. systemctl returns once logind has
// started the shutdown, so the response still reaches the kiosk before the network goes down.
func (s *server) power(action string) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		output, err := s.run(r.Context(), "systemctl", action)
		if err != nil {
			s.log.Error(action, "err", err, "output", string(output))

			reason := strings.TrimSpace(string(output))
			if reason == "" {
				reason = err.Error()
			}

			writeError(w, http.StatusBadGateway, "systemctl "+action+" failed: "+reason)
			return
		}

		s.log.Info(action)

		writeJSON(w, http.StatusOK, map[string]any{"ok": true})
	}
}

// lpArgs builds the lp command line. Single prints get top priority so a customer's
// first print is not stuck behind someone else's batch.
func lpArgs(printer, path string, copies int, cut bool) []string {
	media := mediaUncut
	if cut {
		media = mediaCut
	}

	priority := 100
	if copies > 1 {
		priority = 1
	}

	return []string{
		"-d", printer,
		"-o", "media=" + media,
		"-n", strconv.Itoa(copies),
		"-q", strconv.Itoa(priority),
		path,
	}
}

var errNotPNG = errors.New("not a PNG")

// savePNG writes the upload to a temporary file after checking it really is a PNG.
func savePNG(paper io.Reader) (string, error) {
	head := make([]byte, 512)
	n, err := io.ReadFull(paper, head)
	if err != nil && !errors.Is(err, io.ErrUnexpectedEOF) {
		return "", errNotPNG
	}
	head = head[:n]

	if http.DetectContentType(head) != "image/png" {
		return "", errNotPNG
	}

	file, err := os.CreateTemp("", "pictory-*.png")
	if err != nil {
		return "", err
	}
	defer file.Close()

	if _, err := io.Copy(file, io.MultiReader(bytes.NewReader(head), paper)); err != nil {
		os.Remove(file.Name())
		return "", err
	}

	return file.Name(), nil
}

func execRunner(ctx context.Context, name string, args ...string) ([]byte, error) {
	ctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()

	return exec.CommandContext(ctx, name, args...).CombinedOutput()
}

func dryRunner(logger *slog.Logger) runner {
	return func(_ context.Context, name string, args ...string) ([]byte, error) {
		logger.Info("dry run", "command", name, "args", args)

		return []byte("dry run: " + name + " " + strings.Join(args, " ")), nil
	}
}

func parseOrigins(value string) map[string]bool {
	origins := map[string]bool{}

	for origin := range strings.SplitSeq(value, ",") {
		if origin = strings.TrimSpace(origin); origin != "" {
			origins[strings.TrimSuffix(origin, "/")] = true
		}
	}

	return origins
}

func env(key, fallback string) string {
	if value := os.Getenv(key); value != "" {
		return value
	}

	return fallback
}

func writeJSON(w http.ResponseWriter, status int, body any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	json.NewEncoder(w).Encode(body)
}

func writeError(w http.ResponseWriter, status int, message string) {
	writeJSON(w, status, map[string]any{"ok": false, "message": message})
}
