-- Script auxiliar opcional para instalaciones manuales fuera de Docker.
-- En Docker Compose, MYSQL_DATABASE crea el esquema automaticamente.
CREATE DATABASE IF NOT EXISTS integracion_academica
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_0900_ai_ci;
