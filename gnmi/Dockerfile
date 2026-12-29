# syntax=docker/dockerfile:1

# Build a static gateway binary
FROM docker.io/library/golang:1.27-alpine AS build

WORKDIR /src

COPY go.mod go.sum ./
RUN go mod download

COPY . .

ARG VERSION=1.0.0
RUN CGO_ENABLED=0 go build -trimpath -ldflags "-s -w -X main.version=${VERSION}" -o /out/gnmi-gateway ./cmd/gnmi-gateway

# Run it as a non-root user in a minimal image
FROM gcr.io/distroless/static-debian13:nonroot

COPY --from=build /out/gnmi-gateway /usr/local/bin/gnmi-gateway

USER nonroot:nonroot

ENTRYPOINT ["/usr/local/bin/gnmi-gateway"]